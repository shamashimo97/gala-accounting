<?php

namespace App\Services\Ledger;

use App\Exceptions\PeriodLockedException;
use App\Models\Account;
use App\Models\Channel;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Support\Money;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * S13: a manual adjustment by an accountant.
 *
 * [RULE] Balanced, with a mandatory memo, in an open period only. If it touches Client Money (or Due
 * from Gala Guests) it must be entered as a pair, and both sides are posted together.
 */
class ManualJournals
{
    public function __construct(private JournalPairService $journals) {}

    /**
     * @param  array<string, mixed>  $input  scope: gala | landlord | pair; date; memo; landlord_id;
     *                                       lines / landlord_lines: [account (code), debit, credit, channel_id]
     * @return list<JournalEntry>
     */
    public function post(array $input): array
    {
        $data = Validator::make($input, [
            'scope' => ['required', Rule::in(['gala', 'landlord', 'pair'])],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(config('gala.timezone'))->toDateString()],
            'memo' => ['required', 'string', 'min:5', 'max:240'],
            'landlord_id' => ['nullable', 'required_unless:scope,gala', Rule::exists('landlords', 'id')],
            'lines' => ['nullable', 'array'],
            'landlord_lines' => ['nullable', 'array'],
        ], ['memo.required' => 'Say why this adjustment is being made. The memo is mandatory.', 'date.before_or_equal' => 'A journal cannot be dated in the future.'])->validate();

        $landlord = isset($data['landlord_id']) ? Landlord::findOrFail($data['landlord_id']) : null;
        $gala = $this->lines($data['lines'] ?? [], Account::GALA, $landlord, 'lines');
        $own = $this->lines($data['landlord_lines'] ?? [], Account::LANDLORD, $landlord, 'landlord_lines');
        $context = ['source_type' => 'manual', 'details' => ['memo' => $data['memo']]];
        $text = 'Manual adjustment: '.$data['memo'];

        try {
            return match ($data['scope']) {
                'gala' => [$this->journals->postGala($data['date'], 'S13', $text, $gala, $context)],
                'landlord' => [$this->journals->postLandlord($landlord, $data['date'], 'S13', $text, $own, $context)],
                'pair' => array_values($this->journals->postPair($landlord, $data['date'], 'S13', $text, $gala, $own, $context)),
            };
        } catch (LogicException|PeriodLockedException $e) {
            throw ValidationException::withMessages(['lines' => $e->getMessage()]);
        }
    }

    private function lines(array $rows, string $book, ?Landlord $landlord, string $field): array
    {
        $lines = [];

        foreach ($rows as $row) {
            $code = trim((string) ($row['account'] ?? ''));
            [$debit, $credit] = [(string) ($row['debit'] ?? ''), (string) ($row['credit'] ?? '')];

            if ($code === '' && $debit === '' && $credit === '') {
                continue;
            }

            $account = Account::where('book', $book)->where('code', $code)->first();
            if ($account === null) {
                throw ValidationException::withMessages([$field => "Account {$code} is not in the ".($book === Account::GALA ? 'Gala Guests' : 'landlord').' chart of accounts.']);
            }
            foreach ([$debit, $credit] as $amount) {
                if ($amount !== '' && ! preg_match('/^\d{1,11}(\.\d{1,2})?$/', $amount)) {
                    throw ValidationException::withMessages([$field => 'Amounts are positive numbers with at most two decimals.']);
                }
            }
            if ($account->dimension === 'channel' && ! Channel::whereKey($row['channel_id'] ?? 0)->exists()) {
                throw ValidationException::withMessages([$field => "{$account->name} needs a channel."]);
            }

            $lines[] = [
                'account' => $code,
                'debit' => Money::fils($debit === '' ? 0 : $debit),
                'credit' => Money::fils($credit === '' ? 0 : $credit),
                'landlord_id' => $landlord?->id,
                'channel_id' => isset($row['channel_id']) ? (int) $row['channel_id'] : null,
            ];
        }

        return $lines;
    }
}
