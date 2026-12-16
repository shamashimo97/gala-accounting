<?php

namespace Tests\Feature\Hostaway;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** A small in-memory Hostaway: tests change $listings / $remote between syncs. */
trait FakesHostaway
{
    /** @var list<array<string, mixed>> */
    protected array $listings = [];

    /** @var array<int, array<string, mixed>> keyed by reservation id */
    protected array $remote = [];

    /** @var list<array<string, mixed>> Hostaway "Expenses & Extras" */
    protected array $hostawayExpenses = [];

    protected int $tokenRequests = 0;

    /** Like the live account: the list endpoint returns an empty financeField; the single endpoint has it. */
    protected bool $listOmitsFinance = false;

    /** @var list<int> statuses to answer with, once each, before behaving normally */
    protected array $failNext = [];

    protected function fakeHostaway(): void
    {
        config(['hostaway.account_id' => '12345', 'hostaway.client_secret' => 'test-secret', 'hostaway.page_size' => 2]);
        Sleep::fake();

        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if (str_ends_with($path, '/accessTokens')) {
                $this->tokenRequests++;

                return $request['client_secret'] === 'test-secret'
                    ? Http::response(['token_type' => 'Bearer', 'expires_in' => 15897600, 'access_token' => 'token-'.$this->tokenRequests])
                    : Http::response(['error' => 'invalid_client'], 401);
            }

            if ($this->failNext !== []) {
                $status = array_shift($this->failNext);

                return Http::response(['status' => 'fail', 'message' => 'simulated'], $status, $status === 429 ? ['X-RateLimit-Retry-After' => (string) (time() + 2)] : []);
            }

            if (! str_starts_with((string) $request->header('Authorization')[0], 'Bearer token-')) {
                return Http::response(['status' => 'fail'], 403);
            }

            if (str_ends_with($path, '/listings')) {
                return $this->page($this->listings, $query);
            }

            if (str_ends_with($path, '/expenses')) {
                return $this->page($this->hostawayExpenses, $query);
            }

            if (str_ends_with($path, '/reservations')) {
                $rows = array_values(array_filter($this->remote, fn ($r) => (! isset($query['arrivalStartDate']) || $r['arrivalDate'] >= $query['arrivalStartDate'])
                    && (! isset($query['arrivalEndDate']) || $r['arrivalDate'] <= $query['arrivalEndDate'])
                    && (! isset($query['departureStartDate']) || $r['departureDate'] >= $query['departureStartDate'])
                    && (! isset($query['listingId']) || (int) $r['listingMapId'] === (int) $query['listingId'])));

                if ($this->listOmitsFinance) {
                    $rows = array_map(fn ($r) => ['financeField' => []] + $r, $rows);
                }

                return $this->page($rows, $query);
            }

            if (preg_match('#/reservations/(\d+)$#', $path, $m)) {
                return isset($this->remote[(int) $m[1]])
                    ? Http::response(['status' => 'success', 'result' => $this->remote[(int) $m[1]]])
                    : Http::response(['status' => 'fail', 'message' => 'Resource not found'], 404);
            }

            return Http::response(['status' => 'fail'], 404);
        });
    }

    private function page(array $rows, array $query)
    {
        return Http::response([
            'status' => 'success',
            'result' => array_slice($rows, (int) ($query['offset'] ?? 0), (int) ($query['limit'] ?? 100)),
            'count' => count($rows),
            'limit' => (int) ($query['limit'] ?? 100),
            'offset' => (int) ($query['offset'] ?? 0),
        ]);
    }

    /** A reservation whose breakdown ties: 900 + 150 + 100 = 1,150; less 172.50 = 977.50 payout. */
    protected function hostawayReservation(int $id, array $overrides = [], ?array $finance = null): array
    {
        $finance ??= [
            ['name' => 'baseRate', 'type' => 'price', 'title' => 'Base rate', 'total' => 900],
            ['name' => 'cleaningFee', 'type' => 'fee', 'title' => 'Cleaning fee', 'total' => 150],
            ['name' => 'vat', 'type' => 'tax', 'title' => 'VAT', 'total' => 100],
            ['name' => 'hostChannelFee', 'type' => 'commissions', 'title' => 'Host channel fee', 'total' => 172.5],
        ];

        return $overrides + [
            'id' => $id,
            'hostawayReservationId' => $id,
            'listingMapId' => 419948,
            'listingName' => 'Urban Oasis | 1BR canal view',
            'channelId' => 2018,
            'channelName' => 'airbnbOfficial',
            'channelReservationId' => 'HM'.$id,
            'status' => 'new',
            'guestName' => 'Test Guest',
            'guestEmail' => 'guest@example.com',
            'numberOfGuests' => 2,
            'reservationDate' => '2026-09-20 08:15:00',
            'arrivalDate' => '2026-10-05',
            'departureDate' => '2026-10-08',
            'nights' => 3,
            'currency' => 'AED',
            'totalPrice' => 1150,
            'airbnbExpectedPayoutAmount' => 977.5,
            'latestActivityOn' => '2026-09-20 08:15:00',
            'hostNote' => null,
            'financeField' => array_map(fn ($f, $i) => $f + ['id' => $i + 1, 'isDeleted' => 0, 'isIncludedInTotalPrice' => 1], $finance, array_keys($finance)),
        ];
    }
}
