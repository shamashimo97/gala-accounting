<?php

namespace App\Mcp\Tools;

use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Services\Ledger\LedgerReports;
use App\Services\Ledger\ManualJournals;
use App\Support\Money;

/** The two sets of books: Gala Guests', and one per landlord, mirrored through client money. */
final class LedgerTools
{
    /** @return list<Tool> */
    public static function tools(): array
    {
        $line = S::object(['account!' => S::string('Account code', 10), 'debit' => S::money(), 'credit' => S::money(), 'channel_id' => S::int('For channel accounts')]);

        return [
            Tool::make('ledger_overview', 'Both books at a glance: Gala\'s trial balance, client money held per landlord with its mirror check, and any integrity problem.')
                ->covers('LedgerController@index')
                ->handle(function () {
                    $reports = app(LedgerReports::class);
                    $landlords = Landlord::orderBy('code')->get()->map(fn (Landlord $l) => ['landlord_id' => $l->id, 'code' => $l->code] + $reports->mirror($l));

                    return Result::ok([
                        'gala_trial_balance' => self::tb($reports->trialBalance(Account::GALA)),
                        'landlords' => $landlords,
                        'client_money_held' => Money::decimal($landlords->sum(fn ($r) => Money::fils($r['client_money']))),
                        'problems' => $reports->integrityProblems(),
                    ], count($reports->integrityProblems()).' integrity problem(s).');
                }),

            Tool::make('list_journals', 'Journal entries, newest first, with filters.')
                ->covers('LedgerController@journals')
                ->args(['book' => S::enum(['gala', 'landlord']), 'landlord_id' => S::int(), 'stage' => S::string('e.g. S2, S3a, S13, EXP, VATC', 10),
                    'month' => S::month(), 'ref_or_reservation' => S::string('', 60), 'hide_reversed' => S::bool(), 'limit' => S::int('Up to 500, default 100')])
                ->handle(function (array $a) {
                    $rows = JournalEntry::query()->withSum('lines as total', 'debit')
                        ->when($a['book'] ?? null, fn ($q, $v) => $q->where('book', $v))
                        ->when($a['landlord_id'] ?? null, fn ($q, $id) => $q->where(fn ($w) => $w->where('landlord_id', $id)->orWhereHas('lines', fn ($l) => $l->where('landlord_id', $id))))
                        ->when($a['stage'] ?? null, fn ($q, $v) => $q->where('stage', $v))
                        ->when($a['hide_reversed'] ?? false, fn ($q) => $q->standing())
                        ->when($a['month'] ?? null, fn ($q, $m) => $q->whereBetween('entry_date', [$m.'-01', date('Y-m-t', strtotime($m.'-01')).' 23:59:59']))
                        ->when($a['ref_or_reservation'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('ref', 'like', "%{$t}%")->orWhereHas('reservation', fn ($r) => $r->where('hostaway_reservation_id', $t))))
                        ->orderByDesc('entry_date')->orderByDesc('id')->limit(min(500, (int) ($a['limit'] ?? 100)))->get();

                    return Result::ok($rows, $rows->count().' journal entr'.($rows->count() === 1 ? 'y' : 'ies').'.');
                }),

            Tool::make('get_journal', 'One journal entry with its lines and, for a mirrored pair, the other book\'s side.')
                ->covers('LedgerController@entry')
                ->args(['journal_id!' => S::int()])
                ->handle(function (array $a) {
                    $entry = JournalEntry::findOrFail($a['journal_id']);
                    $sides = ($entry->pair_id ? JournalEntry::where('pair_id', $entry->pair_id)->orderBy('book')->get() : collect([$entry]))
                        ->load(['lines.account:id,book,code,name', 'reversal:id,ref,reverses_id', 'reverses:id,ref']);

                    return Result::ok($sides, $entry->ref.'.');
                }),

            Tool::make('trial_balance', 'Trial balance of Gala Guests\' books, or of one landlord\'s books, at a date.')
                ->covers('LedgerController@trialBalance')
                ->args(['landlord_id' => S::int('A landlord\'s own books; leave out for Gala Guests'), 'as_of' => S::date()])
                ->handle(function (array $a) {
                    $landlord = isset($a['landlord_id']) ? Landlord::findOrFail($a['landlord_id']) : null;
                    $tb = app(LedgerReports::class)->trialBalance($landlord ? Account::LANDLORD : Account::GALA, $landlord?->id, $a['as_of'] ?? null);

                    return Result::ok(self::tb($tb), 'Debits '.$tb['debit'].', credits '.$tb['credit'].'.');
                }),

            Tool::make('ledger_account', 'One account\'s entries with a running balance. For a landlord\'s account pass landlord_id; Gala\'s Client Money can be filtered to one landlord.')
                ->covers('LedgerController@account', 'LedgerController@landlord')
                ->args(['account_code!' => S::string('', 10), 'book' => S::enum(['gala', 'landlord'], 'Default gala'), 'landlord_id' => S::int()])
                ->handle(function (array $a) {
                    $book = $a['book'] ?? Account::GALA;
                    $account = Account::of($book, $a['account_code']);
                    $landlord = isset($a['landlord_id']) ? Landlord::findOrFail($a['landlord_id']) : null;
                    if ($book === Account::LANDLORD && $landlord === null) {
                        throw new ToolError('A landlord account needs landlord_id.');
                    }
                    $rows = app(LedgerReports::class)->accountLedger($account, $book === Account::LANDLORD ? $landlord->id : null,
                        $book === Account::GALA && $landlord ? ['landlord_id' => $landlord->id] : []);

                    return Result::ok(['account' => $account->only(['code', 'name', 'type', 'book']), 'rows' => $rows], "{$account->code} {$account->name}.");
                }),

            Tool::make('ledger_balance', 'The balance of one account at a date (positive = debit).')
                ->args(['account_code!' => S::string('', 10), 'book' => S::enum(['gala', 'landlord']), 'landlord_id' => S::int(), 'as_of' => S::date()])
                ->handle(function (array $a) {
                    $book = $a['book'] ?? Account::GALA;
                    $fils = app(LedgerReports::class)->balance($book, $a['account_code'], $book === Account::LANDLORD ? ($a['landlord_id'] ?? null) : null, $a['as_of'] ?? null,
                        $book === Account::GALA && isset($a['landlord_id']) ? ['landlord_id' => $a['landlord_id']] : []);

                    return Result::ok(['balance' => Money::decimal($fils)], "{$a['account_code']}: ".Money::decimal($fils).'.');
                }),

            Tool::make('post_manual_journal', 'A manual adjustment (S13): balanced lines, a mandatory memo, an open period, not future-dated. Touching client money needs scope "pair" so both books move.')
                ->scope('write:finance')->can('post-journals')->confirm()->covers('LedgerController@store')
                ->args(['scope!' => S::enum(['gala', 'landlord', 'pair']), 'date!' => S::date(), 'memo!' => S::string('Why (5 to 240 characters)', 240),
                    'landlord_id' => S::int('Required for landlord and pair'), 'lines' => S::list($line, 'Gala Guests\' lines'), 'landlord_lines' => S::list($line, 'The landlord\'s lines')])
                ->handle(function (array $a) {
                    $entries = app(ManualJournals::class)->post($a);

                    return Result::ok($entries, 'Posted '.implode(' and ', array_map(fn ($e) => $e->ref, $entries)).'.');
                }),
        ];
    }

    private static function tb(array $tb): array
    {
        return [
            'rows' => collect($tb['rows'])->where('active', true)->map(fn ($r) => ['code' => $r['account']->code, 'name' => $r['account']->name, 'type' => $r['account']->type,
                'debit' => Money::decimal($r['debit']), 'credit' => Money::decimal($r['credit'])])->values(),
            'debit' => $tb['debit'], 'credit' => $tb['credit'],
        ] + array_diff_key($tb, ['rows' => 1, 'debit' => 1, 'credit' => 1]);
    }
}
