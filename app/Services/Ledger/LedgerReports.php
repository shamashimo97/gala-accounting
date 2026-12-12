<?php

namespace App\Services\Ledger;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only views of the two books: balances, trial balance, account ledgers, mirror and integrity checks. */
class LedgerReports
{
    /**
     * Debits less credits on one account, in fils. Memo entries never count.
     *
     * @param  array{landlord_id?: int, channel_id?: int}  $dimension
     */
    public function balance(string $book, string $code, ?int $bookLandlordId = null, ?string $asOf = null, array $dimension = []): int
    {
        $row = $this->lines($book, $bookLandlordId, $asOf)
            ->where('accounts.code', $code)
            ->when($dimension['landlord_id'] ?? null, fn ($q, $id) => $q->where('journal_lines.landlord_id', $id))
            ->when($dimension['channel_id'] ?? null, fn ($q, $id) => $q->where('journal_lines.channel_id', $id))
            ->selectRaw('COALESCE(SUM(journal_lines.debit), 0) AS d, COALESCE(SUM(journal_lines.credit), 0) AS c')->first();

        return Money::fils($row->d) - Money::fils($row->c);
    }

    /** What Gala holds for the landlord (credit balance), in fils. */
    public function clientMoney(Landlord $landlord, ?string $asOf = null): int
    {
        return -$this->balance(Account::GALA, Account::CLIENT_MONEY, null, $asOf, ['landlord_id' => $landlord->id]);
    }

    /** What the landlord's book says Gala owes (debit balance), in fils. */
    public function dueFromGala(Landlord $landlord, ?string $asOf = null): int
    {
        return $this->balance(Account::LANDLORD, Account::DUE_FROM_GALA, $landlord->id, $asOf);
    }

    /**
     * [RULE] Mirror check: Gala's Client Money for the landlord equals the landlord's Due from Gala Guests.
     *
     * @return array{client_money: string, due_from_gala: string, difference: string, ok: bool}
     */
    public function mirror(Landlord $landlord, ?string $asOf = null): array
    {
        $client = $this->clientMoney($landlord, $asOf);
        $due = $this->dueFromGala($landlord, $asOf);

        return ['client_money' => Money::decimal($client), 'due_from_gala' => Money::decimal($due), 'difference' => Money::decimal($client - $due), 'ok' => $client === $due];
    }

    /**
     * @return array{rows: Collection, debit: string, credit: string, balanced: bool}
     */
    public function trialBalance(string $book, ?int $bookLandlordId = null, ?string $asOf = null): array
    {
        $sums = $this->lines($book, $bookLandlordId, $asOf)
            ->groupBy('journal_lines.account_id')
            ->selectRaw('journal_lines.account_id, SUM(journal_lines.debit) AS d, SUM(journal_lines.credit) AS c')
            ->get()->keyBy('account_id');

        $rows = Account::where('book', $book)->orderBy('code')->get()->map(function (Account $account) use ($sums) {
            $net = Money::fils($sums[$account->id]->d ?? 0) - Money::fils($sums[$account->id]->c ?? 0);

            return ['account' => $account, 'debit' => max($net, 0), 'credit' => max(-$net, 0), 'active' => isset($sums[$account->id])];
        });

        [$debit, $credit] = [$rows->sum('debit'), $rows->sum('credit')];

        return ['rows' => $rows, 'debit' => Money::decimal($debit), 'credit' => Money::decimal($credit), 'balanced' => $debit === $credit];
    }

    /**
     * The lines of one account, oldest first, with a running balance in the account's natural direction.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function accountLedger(Account $account, ?int $bookLandlordId = null, array $dimension = []): Collection
    {
        $running = 0;
        $sign = $account->isDebitNormal() ? 1 : -1;

        return $this->lines($account->book, $bookLandlordId)
            ->where('journal_lines.account_id', $account->id)
            ->when($dimension['landlord_id'] ?? null, fn ($q, $id) => $q->where('journal_lines.landlord_id', $id))
            ->when($dimension['channel_id'] ?? null, fn ($q, $id) => $q->where('journal_lines.channel_id', $id))
            ->orderBy('journal_entries.entry_date')->orderBy('journal_entries.id')->orderBy('journal_lines.id')
            ->get(['journal_lines.debit', 'journal_lines.credit', 'journal_lines.description as line_description', 'journal_entries.id as entry_id',
                'journal_entries.ref', 'journal_entries.entry_date', 'journal_entries.stage', 'journal_entries.description', 'journal_entries.reservation_id'])
            ->map(function ($row) use (&$running, $sign) {
                $running += $sign * (Money::fils($row->debit) - Money::fils($row->credit));

                return [
                    'entry_id' => $row->entry_id, 'ref' => $row->ref, 'date' => substr($row->entry_date, 0, 10), 'stage' => $row->stage,
                    'description' => $row->line_description ?: $row->description, 'reservation_id' => $row->reservation_id,
                    'debit' => Money::fils($row->debit), 'credit' => Money::fils($row->credit), 'balance' => $running,
                ];
            });
    }

    /**
     * Everything that must hold for the books to be trusted. An empty list means all good.
     *
     * @return list<string>
     */
    public function integrityProblems(): array
    {
        $problems = [];

        // Every posted entry balances.
        $unbalanced = DB::table('journal_entries')->join('journal_lines', 'journal_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.kind', JournalEntry::POSTED)->groupBy('journal_entries.id', 'journal_entries.ref')
            ->havingRaw('ROUND(SUM(journal_lines.debit) - SUM(journal_lines.credit), 2) <> 0')->pluck('journal_entries.ref');
        foreach ($unbalanced as $ref) {
            $problems[] = "{$ref} does not balance";
        }

        $empty = JournalEntry::posted()->whereDoesntHave('lines')->pluck('ref');
        foreach ($empty as $ref) {
            $problems[] = "{$ref} is a posted entry with no lines";
        }

        // Every pair has exactly one Gala side and one landlord side.
        $pairs = DB::table('journal_entries')->whereNotNull('pair_id')->groupBy('pair_id')
            ->selectRaw("pair_id, COUNT(*) AS n, SUM(CASE WHEN book = 'gala' THEN 1 ELSE 0 END) AS g, MIN(ref) AS ref")->get();
        foreach ($pairs as $pair) {
            if ((int) $pair->n !== 2 || (int) $pair->g !== 1) {
                $problems[] = "Pair {$pair->pair_id} ({$pair->ref}) does not have exactly one Gala side and one landlord side";
            }
        }

        // Client Money or Due from Gala Guests posted outside a pair.
        $orphans = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')->whereNull('journal_entries.pair_id')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('accounts.book', Account::GALA)->where('accounts.code', Account::CLIENT_MONEY))
                ->orWhere(fn ($w) => $w->where('accounts.book', Account::LANDLORD)->where('accounts.code', Account::DUE_FROM_GALA)))
            ->distinct()->pluck('journal_entries.ref');
        foreach ($orphans as $ref) {
            $problems[] = "{$ref} touches client money without its mirror entry";
        }

        // Each book balances, and each landlord's mirror holds.
        if (! $this->trialBalance(Account::GALA)['balanced']) {
            $problems[] = 'Gala Guests trial balance does not balance';
        }

        $total = 0;
        foreach (Landlord::orderBy('code')->get() as $landlord) {
            if (! $this->trialBalance(Account::LANDLORD, $landlord->id)['balanced']) {
                $problems[] = "{$landlord->code} trial balance does not balance";
            }

            $mirror = $this->mirror($landlord);
            if (! $mirror['ok']) {
                $problems[] = "{$landlord->code} mirror check: Client Money {$mirror['client_money']} but Due from Gala Guests {$mirror['due_from_gala']}";
            }
            $total += Money::fils($mirror['due_from_gala']);
        }

        // Client money liability = sum of landlord balances.
        $liability = -$this->balance(Account::GALA, Account::CLIENT_MONEY);
        if ($liability !== $total) {
            $problems[] = 'Client Money liability '.Money::decimal($liability).' does not equal the landlords\' balances '.Money::decimal($total);
        }

        return $problems;
    }

    private function lines(string $book, ?int $bookLandlordId, ?string $asOf = null)
    {
        return DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.kind', JournalEntry::POSTED)
            ->where('journal_entries.book', $book)
            ->when($book === Account::LANDLORD && $bookLandlordId, fn ($q) => $q->where('journal_entries.landlord_id', $bookLandlordId))
            ->when($asOf, fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $asOf));
    }
}
