<?php

namespace App\Services\Hostaway;

use App\Exceptions\HostawayException;
use Generator;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Read-only client for the Hostaway API. Nothing here ever writes to Hostaway.
 *
 * Token: OAuth2 client credentials, cached encrypted and renewed before it expires or as soon as
 * Hostaway answers 403. Rate limit: 200 calls per 10 seconds; a 429 waits for the time Hostaway names.
 */
class HostawayClient
{
    private const TOKEN_KEY = 'hostaway.access_token';

    private const MAX_ATTEMPTS = 4;

    public function isConfigured(): bool
    {
        return filled(config('hostaway.account_id')) && filled(config('hostaway.client_secret'));
    }

    /** @return array{listings: int} */
    public function testConnection(): array
    {
        $this->forgetToken();
        $response = $this->get('listings', ['limit' => 1]);

        return ['listings' => (int) ($response['count'] ?? count($response['result'] ?? []))];
    }

    /** @return Generator<int, array<string, mixed>> */
    public function listings(): Generator
    {
        yield from $this->paginate('listings', []);
    }

    /**
     * Reservations with check-in between the two dates (inclusive), with their finance fields.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function reservationsByArrival(string $from, string $to): Generator
    {
        $rows = $this->paginate('reservations', [
            'arrivalStartDate' => $from,
            'arrivalEndDate' => $to,
            'includeResources' => 1,
            'sortOrder' => 'arrivalDate',
        ]);

        foreach ($rows as $row) {
            // The list endpoint can come back with an empty financeField (seen on the live account, Dec 2026)
            // while the single-reservation endpoint carries the full breakdown. Fetch those one by one.
            if (empty($row['financeField']) && (float) ($row['totalPrice'] ?? 0) != 0.0 && isset($row['id'])) {
                $row = $this->reservation((int) $row['id']) ?? $row;
            }

            yield $row;
        }
    }

    /**
     * One listing's reservations whose stay touches the window: check-in on or before $to and check-out on
     * or after $from. Cancelled bookings are included. Used to re-pull a property before its monthly statement.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function reservationsForListing(int $listingId, string $from, string $to): Generator
    {
        $rows = $this->paginate('reservations', [
            'listingId' => $listingId,
            'arrivalEndDate' => $to,
            'departureStartDate' => $from,
            'includeResources' => 1,
            'sortOrder' => 'arrivalDate',
        ]);

        foreach ($rows as $row) {
            if (empty($row['financeField']) && (float) ($row['totalPrice'] ?? 0) != 0.0 && isset($row['id'])) {
                $row = $this->reservation((int) $row['id']) ?? $row;
            }

            yield $row;
        }
    }

    /**
     * Hostaway "Expenses & Extras" (Financial reporting). Negative amounts are expenses, positive are extras.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function expenses(): Generator
    {
        yield from $this->paginate('expenses', []);
    }

    /** @return array<string, mixed>|null null when Hostaway does not know the reservation */
    public function reservation(int $id): ?array
    {
        $response = $this->get("reservations/{$id}", ['includeResources' => 1], allowNotFound: true);

        return $response === null ? null : ($response['result'] ?? null);
    }

    public function forgetToken(): void
    {
        Cache::forget(self::TOKEN_KEY);
    }

    /** @return Generator<int, array<string, mixed>> */
    private function paginate(string $path, array $query): Generator
    {
        $limit = (int) config('hostaway.page_size');
        $offset = 0;

        do {
            $response = $this->get($path, $query + ['limit' => $limit, 'offset' => $offset]);
            $rows = $response['result'] ?? [];

            foreach ($rows as $row) {
                yield $row;
            }

            $offset += $limit;
            $total = isset($response['count']) ? (int) $response['count'] : null;
        } while (count($rows) === $limit && ($total === null || $offset < $total));
    }

    /** @return array<string, mixed>|null */
    private function get(string $path, array $query, bool $allowNotFound = false): ?array
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $response = Http::baseUrl(config('hostaway.base_url'))
                ->withToken($this->token())
                ->acceptJson()
                ->timeout((int) config('hostaway.timeout'))
                ->get($path, $query);

            if ($response->successful() && $response->json('status') === 'success') {
                return $response->json();
            }

            if ($response->status() === 404 && $allowNotFound) {
                return null;
            }

            // 403 (and 401) mean the token is no longer valid: renew once and retry.
            if (in_array($response->status(), [401, 403], true) && $attempt === 1) {
                $this->forgetToken();

                continue;
            }

            if ($response->status() === 429 || $response->serverError()) {
                Sleep::for($this->waitSeconds($response, $attempt))->seconds();

                continue;
            }

            break;
        }

        Log::warning('Hostaway request failed', ['path' => $path, 'status' => $response->status()]);

        throw new HostawayException("Hostaway GET {$path} failed with HTTP {$response->status()}: ".$this->errorText($response));
    }

    private function token(): string
    {
        if (! $this->isConfigured()) {
            throw new HostawayException('Hostaway is not configured. Set HOSTAWAY_ACCOUNT_ID and HOSTAWAY_CLIENT_SECRET in .env.');
        }

        if ($cached = Cache::get(self::TOKEN_KEY)) {
            return Crypt::decryptString($cached);
        }

        $response = Http::asForm()->acceptJson()->timeout((int) config('hostaway.timeout'))
            ->post(rtrim(config('hostaway.base_url'), '/').'/accessTokens', [
                'grant_type' => 'client_credentials',
                'client_id' => config('hostaway.account_id'),
                'client_secret' => config('hostaway.client_secret'),
                'scope' => 'general',
            ]);

        $token = $response->json('access_token');

        if (! $response->successful() || blank($token)) {
            throw new HostawayException("Hostaway refused the credentials (HTTP {$response->status()}): ".$this->errorText($response));
        }

        // Renew well before Hostaway's own expiry, and at least every 30 days.
        $ttl = max(60, min((int) $response->json('expires_in', 86400) - 86400, 30 * 86400));
        Cache::put(self::TOKEN_KEY, Crypt::encryptString($token), $ttl);

        return $token;
    }

    /** Hostaway's X-RateLimit-Retry-After is a Unix timestamp, not a delay. */
    private function waitSeconds(Response $response, int $attempt): int
    {
        $retryAt = (int) $response->header('X-RateLimit-Retry-After');

        return $retryAt > 0 ? max(1, min($retryAt - time(), 15)) : min(2 ** $attempt, 15);
    }

    private function errorText(Response $response): string
    {
        $text = $response->json('message') ?? $response->json('result') ?? $response->json('error_description') ?? $response->json('error') ?? 'no detail';

        return mb_substr(is_string($text) ? $text : json_encode($text), 0, 300);
    }
}
