<?php

namespace App\Services\Bank;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Services\Settings;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Optional AI help for the Bank module. Off unless the setting is switched on AND an API key is in .env.
 *
 * Two jobs only: read a PDF statement the text parser could not read, and suggest a match for a line
 * nothing else matched. Both return suggestions a person reviews; nothing here posts or confirms.
 */
class BankAi
{
    public function enabled(): bool
    {
        return (bool) app(Settings::class)->get('bank_ai_enabled') && filled(config('services.anthropic.key'));
    }

    /**
     * Read a PDF statement. Returns ['rows' => [...], 'opening' => fils|null, 'closing' => fils|null] or null.
     *
     * @return array{rows: list<array<string, mixed>>, opening: ?int, closing: ?int}|null
     */
    public function readStatement(UploadedFile $file, string $text = ''): ?array
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'opening_balance' => ['type' => ['string', 'null'], 'description' => 'Opening balance as printed, decimal, or null'],
                'closing_balance' => ['type' => ['string', 'null'], 'description' => 'Closing balance as printed, decimal, or null'],
                'lines' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'date' => ['type' => 'string', 'description' => 'Booking date, YYYY-MM-DD'],
                            'value_date' => ['type' => ['string', 'null'], 'description' => 'Value date YYYY-MM-DD if printed'],
                            'amount' => ['type' => 'string', 'description' => 'Signed decimal with two places, no thousands separators: money in is positive, money out is negative'],
                            'reference' => ['type' => ['string', 'null']],
                            'description' => ['type' => 'string'],
                            'balance' => ['type' => ['string', 'null'], 'description' => 'Running balance after the line if printed'],
                        ],
                        'required' => ['date', 'value_date', 'amount', 'reference', 'description', 'balance'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['opening_balance', 'closing_balance', 'lines'],
            'additionalProperties' => false,
        ];

        $data = $this->ask([
            ['type' => 'document', 'source' => [
                'type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode($file->getContent()),
            ]],
            ['type' => 'text', 'text' => 'This is a bank statement. Copy out every movement exactly as printed, in the order printed. '
                .'Do not skip, merge, total or invent lines, and do not include opening/closing balance rows as movements. '
                .'If a figure is unreadable, leave the line out rather than guessing.'],
        ], $schema, 'high');

        if ($data === null || ! is_array($data['lines'] ?? null) || $data['lines'] === []) {
            return null;
        }

        $rows = [];
        foreach ($data['lines'] as $i => $line) {
            try {
                $rows[] = [
                    'line' => $i + 1,
                    'booked_on' => Carbon::createFromFormat('Y-m-d', (string) $line['date'])->toDateString(),
                    'value_date' => filled($line['value_date'] ?? null) ? Carbon::createFromFormat('Y-m-d', (string) $line['value_date'])->toDateString() : null,
                    'amount' => Money::fils((string) $line['amount']),
                    'reference' => filled($line['reference'] ?? null) ? mb_substr((string) $line['reference'], 0, 120) : null,
                    'description' => mb_substr((string) ($line['description'] ?? ''), 0, 500),
                    'balance' => filled($line['balance'] ?? null) ? Money::fils((string) $line['balance']) : null,
                    'raw' => $line,
                ];
            } catch (Throwable) {
                return null; // A line the AI could not give cleanly: do not hand over a partial statement.
            }
        }

        return [
            'rows' => $rows,
            'opening' => filled($data['opening_balance'] ?? null) ? Money::fils((string) $data['opening_balance']) : null,
            'closing' => filled($data['closing_balance'] ?? null) ? Money::fils((string) $data['closing_balance']) : null,
        ];
    }

    /**
     * Suggest which expected movement a bank line belongs to. Returns ['key', 'confidence' 0-100, 'reason'] or null.
     *
     * @param  array<string, mixed>  $line  date, amount (decimal), reference, description
     * @param  list<array<string, mixed>>  $candidates  each with key, description, reference, amount, expected_date
     * @return array{key: string, confidence: int, reason: string}|null
     */
    public function suggestMatch(array $line, array $candidates): ?array
    {
        if ($candidates === []) {
            return null;
        }

        $schema = [
            'type' => 'object',
            'properties' => [
                'key' => ['type' => ['string', 'null'], 'description' => 'The key of the best candidate, or null if none fits'],
                'confidence' => ['type' => 'integer', 'description' => '0 to 100'],
                'reason' => ['type' => 'string', 'description' => 'One short sentence'],
            ],
            'required' => ['key', 'confidence', 'reason'],
            'additionalProperties' => false,
        ];

        $data = $this->ask([
            ['type' => 'text', 'text' => "A bank statement line needs matching to one expected movement.\n\nBank line:\n"
                .json_encode($line, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
                ."\n\nCandidates:\n".json_encode($candidates, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
                ."\n\nPick the candidate this line most likely settles, judging by reference, counterparty named in the narrative, "
                .'amount and date. Answer null when nothing fits; a wrong match is worse than none.'],
        ], $schema, 'low');

        $keys = array_column($candidates, 'key');
        if ($data === null || ! in_array($data['key'] ?? null, $keys, true)) {
            return null;
        }

        return [
            'key' => (string) $data['key'],
            'confidence' => max(0, min(100, (int) ($data['confidence'] ?? 0))),
            'reason' => mb_substr((string) ($data['reason'] ?? ''), 0, 300),
        ];
    }

    /** One structured-output request. Returns the decoded JSON, or null on any failure (the caller falls back). */
    private function ask(array $content, array $schema, string $effort): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        try {
            $message = $this->client()->messages->create(
                model: (string) config('services.anthropic.model', 'claude-opus-5-5'),
                maxTokens: 16000,
                messages: [['role' => 'user', 'content' => $content]],
                outputConfig: ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => $schema]],
            );
        } catch (AuthenticationException $e) {
            Log::warning('Bank AI: the API key was refused.');

            return null;
        } catch (RateLimitException $e) {
            Log::warning('Bank AI: rate limited.');

            return null;
        } catch (APIStatusException $e) {
            Log::warning('Bank AI: request failed.', ['status' => $e->getCode(), 'type' => $e->getType()]);

            return null;
        } catch (APIConnectionException $e) {
            Log::warning('Bank AI: could not reach the API.');

            return null;
        }

        if ($message->stopReason !== 'end_turn') {
            Log::warning('Bank AI: no complete answer.', ['stop_reason' => $message->stopReason]);

            return null;
        }

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);

                return is_array($data) ? $data : null;
            }
        }

        return null;
    }

    protected function client(): Client
    {
        return new Client(apiKey: (string) config('services.anthropic.key'));
    }
}
