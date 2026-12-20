<?php

namespace App\Mcp\Tools;

use App\Mcp\Call;
use App\Mcp\Present;
use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Mcp\Uploads;
use App\Models\BankAccount;
use App\Models\BankCycle;
use App\Models\BankLine;
use App\Models\BankLineMatch;
use App\Models\BankMatchRule;
use App\Models\ExpectedMovement;
use App\Models\StatementImport;
use App\Services\Bank\BankAccounts;
use App\Services\Bank\BankCycles;
use App\Services\Bank\BankMatching;
use App\Services\Bank\BankReports;
use App\Services\Bank\BankStatements;
use App\Services\Bank\ExpectedMovements;
use App\Services\Bank\HandRecords;
use App\Services\Bank\ReservationAllocator;
use App\Support\Dubai;
use App\Support\Money;
use Illuminate\Support\Facades\Storage;

/**
 * Spec 06 §9: the bank module. Statements are previewed then confirmed; matches post only when
 * confirmed; a cycle locks only when it reconciles to zero. Unlocking a cycle is never available here.
 */
final class BankTools
{
    /** @return list<Tool> */
    public static function tools(): array
    {
        $line = fn (array $a) => BankLine::whereNotNull('bank_account_id')->findOrFail($a['line_id']);
        $cycle = fn (array $a) => BankCycle::findOrFail($a['cycle_id']);
        $import = fn (array $a) => StatementImport::where('kind', StatementImport::BANK)->whereNotNull('bank_account_id')->findOrFail($a['import_id']);

        return [
            // ---- Accounts ----------------------------------------------------------------------
            Tool::make('list_bank_accounts', 'Bank accounts with their ledger account, type, currency and today\'s balance (IBAN by its last 4 characters).')
                ->covers('BankController@accounts')
                ->handle(function () {
                    $cycles = app(BankCycles::class);
                    $rows = BankAccount::with('ledgerAccount:id,code,name')->orderBy('id')->get()
                        ->map(fn (BankAccount $acc) => Present::bank($acc) + ['balance_today' => Money::decimal($cycles->balanceAt($acc, Dubai::today()->toDateString()))]);

                    return Result::ok($rows, $rows->count().' bank account(s).');
                }),

            Tool::make('create_bank_account', 'Add a bank account. It gets its own ledger account (1020 and up) and, with an opening balance, an opening journal (Dr bank / Cr 3900).')
                ->scope('write:finance')->can('manage-bank')->confirm()->covers('BankController@storeAccount')
                ->args(['name!' => S::string('', 100), 'bank' => S::string('', 100), 'iban' => S::string('', 40), 'currency!' => S::string('ISO code', 3),
                    'type!' => S::enum(array_keys(BankAccount::TYPES)), 'opening_balance' => S::money(), 'opening_rate' => S::string('AED per unit, non-AED only', 12),
                    'opening_date!' => S::date(), 'bank_parser_profile_id' => S::int()])
                ->handle(function (array $a, Call $call) {
                    $account = app(BankAccounts::class)->create($a, $call->user);

                    return Result::ok(Present::bank($account), "{$account->name} added with ledger account {$account->glCode()}.");
                }),

            Tool::make('update_bank_account', 'Rename a bank account, change its bank, parser profile, IBAN or active flag.')
                ->scope('write:finance')->can('manage-bank')->covers('BankController@updateAccount')
                ->args(['account_id!' => S::int(), 'name' => S::string('', 100), 'bank' => S::string('', 100), 'iban' => S::string('', 40), 'bank_parser_profile_id' => S::int(), 'active' => S::bool()])
                ->handle(function (array $a) {
                    $account = BankAccount::findOrFail($a['account_id']);
                    $input = array_intersect_key($a, array_flip(['name', 'bank', 'iban', 'bank_parser_profile_id', 'active'])) + $account->only(['name', 'bank', 'bank_parser_profile_id', 'active']);

                    return Result::ok(Present::bank(app(BankAccounts::class)->update($account, $input)), "{$account->name} saved.");
                }),

            // ---- Cycles ------------------------------------------------------------------------
            Tool::make('list_bank_cycles', 'The three statement cycles a month per account (1–10, 11–20, 21–end), their status and line counts, and which are due.')
                ->covers('BankController@index')
                ->args(['month' => S::month(), 'account_id' => S::int()])
                ->handle(function (array $a) {
                    $cycles = app(BankCycles::class);
                    $cycles->ensureAll();
                    app(ExpectedMovements::class)->sync();
                    $month = $a['month'] ?? Dubai::today()->format('Y-m');
                    $rows = BankCycle::where('period', $month)->when($a['account_id'] ?? null, fn ($q, $id) => $q->where('bank_account_id', $id))
                        ->with('account:id,name')->withCount(['lines', 'lines as open_lines_count' => fn ($q) => $q->where('status', '!=', 'matched')])
                        ->orderBy('bank_account_id')->orderBy('number')->get();

                    return Result::ok(['month' => $month, 'cycles' => $rows, 'due' => $cycles->due(), 'month_blockers' => $cycles->monthBlockers($month), 'kpis' => app(BankReports::class)->kpis()],
                        $rows->count()." cycle(s) for {$month}.");
                }),

            Tool::make('get_cycle_status', 'One cycle: the reconciliation checks (uploaded, previous locked, opening and closing balances, every line matched, no suspense, bank = ledger, mirror) with figures, and its lines.')
                ->covers('BankController@cycle')
                ->args(['cycle_id!' => S::int()])
                ->handle(function (array $a) use ($cycle) {
                    $c = $cycle($a)->load('account:id,name,currency');

                    return Result::ok(['cycle' => $c, 'report' => self::report($c), 'lines' => $c->lines()->orderBy('booked_on')->orderBy('id')->get()],
                        "{$c->account->name} {$c->label()}: {$c->status}.");
                }),

            Tool::make('reconcile_cycle', 'Dry-run reconciliation of a cycle: every check and the difference, without changing anything.')
                ->args(['cycle_id!' => S::int()])
                ->handle(function (array $a) use ($cycle) {
                    $report = self::report($cycle($a));

                    return Result::ok($report, $report['ok'] ? 'Reconciles: every check passes.' : collect($report['checks'])->where('ok', false)->count().' check(s) fail.');
                }),

            Tool::make('set_cycle_closing_balance', 'Enter the statement\'s closing balance for a cycle (when the statement file did not carry it).')
                ->scope('write:finance')->can('manage-bank')->covers('BankController@closing')
                ->args(['cycle_id!' => S::int(), 'closing!' => S::money('Closing balance in the account currency')])
                ->handle(fn (array $a) => Result::ok(app(BankCycles::class)->setStatementClosing(BankCycle::findOrFail($a['cycle_id']), $a['closing']), 'Statement closing balance saved.')),

            Tool::make('confirm_no_movement', 'Close a cycle that had no movement: confirm that the closing balance equals the balance brought forward.')
                ->scope('write:finance')->can('manage-bank')->confirm()->covers('BankController@noMovement')
                ->args(['cycle_id!' => S::int(), 'closing!' => S::money()])
                ->handle(fn (array $a, Call $call) => Result::ok(app(BankCycles::class)->confirmNoMovement(BankCycle::findOrFail($a['cycle_id']), $a['closing'], $call->user), 'Confirmed with no movement.')),

            Tool::make('lock_cycle', 'Lock a cycle once every check passes. A locked cycle is read-only; only the Owner can unlock it, in the app.')
                ->scope('write:finance')->can('manage-bank')->confirm()->covers('BankController@lock')
                ->preview(function (array $a) use ($cycle) {
                    $report = self::report($cycle($a));
                    if (! $report['ok']) {
                        throw new ToolError('The cycle cannot be locked: '.collect($report['checks'])->where('ok', false)->pluck('detail')->implode(' '));
                    }

                    return Result::ok($report, 'Every check passes; the cycle can be locked.');
                })
                ->args(['cycle_id!' => S::int()])
                ->handle(function (array $a, Call $call) use ($cycle) {
                    $c = app(BankCycles::class)->lock($cycle($a), $call->user);

                    return Result::ok($c, "{$c->label()} is locked.");
                }),

            // ---- Statements --------------------------------------------------------------------
            Tool::make('upload_bank_statement', 'Read a bank statement upload (CSV, XLSX, PDF, MT940, CAMT.053) for an account and show the preview: lines, balances, which cycles it covers, and any problem. Nothing is imported until confirm_bank_statement.')
                ->scope('write:finance')->can('manage-bank')->covers('BankController@preview')
                ->args(['account_id!' => S::int(), 'upload_id!' => S::string()])
                ->handle(function (array $a) {
                    $account = BankAccount::where('active', true)->findOrFail($a['account_id']);
                    $preview = app(BankStatements::class)->preview($account, app(Uploads::class)->find($a['upload_id'])->asUploadedFile());

                    return Result::ok(['import_id' => $preview->id, 'status' => $preview->status, 'preview' => $preview->preview], "Preview {$preview->id} of {$preview->original_name}. Check it, then confirm_bank_statement.");
                }),

            Tool::make('remap_bank_statement', 'Read a previewed statement again with a column mapping, date format, sign, balances or FX rate (and optionally remember the layout as a parser profile).')
                ->scope('write:finance')->can('manage-bank')->covers('BankController@remap')
                ->args(['import_id!' => S::int(), 'columns' => S::object([], 'date, value_date, description, reference, amount or debit/credit, balance => the file\'s column', open: true),
                    'date_format' => S::string('', 20), 'invert_sign' => S::bool(), 'opening_balance' => S::money(), 'closing_balance' => S::money(), 'fx_rate' => S::string('', 12), 'save_profile' => S::string('', 80)])
                ->handle(function (array $a) use ($import) {
                    $i = app(BankStatements::class)->remap($import($a), array_diff_key($a, ['import_id' => 1]) + ['invert_sign' => false]);

                    return Result::ok(['import_id' => $i->id, 'preview' => $i->preview], 'Read again with the new settings.');
                }),

            Tool::make('get_bank_import', 'A bank statement import: its preview, or once committed its lines with the cycle each fell in. With include_file, the original file as uploaded.')
                ->covers('BankController@showImport', 'BankController@file')
                ->args(['import_id!' => S::int(), 'include_file' => S::bool()])
                ->handle(function (array $a) use ($import) {
                    $i = $import($a)->load('bankAccount:id,name');
                    $data = ['import' => $i, 'preview' => $i->status === 'preview' ? $i->preview : null,
                        'lines' => $i->status === 'committed' ? $i->bankLines()->orderBy('booked_on')->orderBy('id')->get() : []];
                    if ($a['include_file'] ?? false) {
                        $data['file'] = app(Uploads::class)->deliver(Storage::disk('local')->get($i->path), $i->original_name, 'application/octet-stream');
                    }

                    return Result::ok($data, "{$i->original_name}: {$i->status}.");
                }),

            Tool::make('confirm_bank_statement', 'Commit a previewed statement: its lines go into their cycles, the original file is kept with its SHA-256, and matching runs (suggestions wait for confirmation).')
                ->scope('write:finance')->can('manage-bank')->confirm()->covers('BankController@confirmImport')
                ->args(['import_id!' => S::int()])
                ->handle(function (array $a, Call $call) use ($import) {
                    $i = app(BankStatements::class)->confirm($import($a), $call->user);
                    $suggested = $i->bankLines()->where('status', 'suggested')->count();

                    return Result::ok($i, "{$i->rows} bank lines committed. {$suggested} matched automatically and waiting for confirmation.");
                }),

            Tool::make('discard_bank_statement', 'Discard a preview. Nothing was imported.')
                ->scope('write:finance')->can('manage-bank')->covers('BankController@discardImport')
                ->args(['import_id!' => S::int()])
                ->handle(function (array $a) use ($import) {
                    app(BankStatements::class)->discard($import($a));

                    return Result::ok(['discarded' => $a['import_id']], 'Preview discarded.');
                }),

            // ---- Matching ----------------------------------------------------------------------
            Tool::make('list_unmatched_lines', 'Bank lines that still need a person: suggested (waiting for confirmation), unmatched, or unexpected (no suggestion at all).')
                ->covers('BankController@review')
                ->args(['queue' => S::enum(['open', 'review', 'unmatched', 'unexpected', 'matched', 'all'], 'Default open'), 'account_id' => S::int(), 'cycle_id' => S::int(), 'limit' => S::int('Up to 400')])
                ->handle(function (array $a) {
                    $queue = $a['queue'] ?? 'open';
                    $rows = BankLine::whereNotNull('bank_account_id')
                        ->when($a['account_id'] ?? null, fn ($q, $id) => $q->where('bank_account_id', $id))
                        ->when($a['cycle_id'] ?? null, fn ($q, $id) => $q->where('bank_cycle_id', $id))
                        ->when($queue === 'open', fn ($q) => $q->where('status', '!=', 'matched'))
                        ->when($queue === 'review', fn ($q) => $q->where('status', 'suggested'))
                        ->when($queue === 'unmatched', fn ($q) => $q->where('status', 'unmatched'))
                        ->when($queue === 'unexpected', fn ($q) => $q->where('status', 'unmatched')->whereNull('suggestion'))
                        ->when($queue === 'matched', fn ($q) => $q->where('status', 'matched'))
                        ->with('account:id,name')->orderBy('booked_on')->orderBy('id')->limit(min(400, (int) ($a['limit'] ?? 200)))->get();

                    return Result::ok($rows, $rows->count()." line(s) in {$queue}.");
                }),

            Tool::make('suggest_matches', 'For one line: its stored suggestion and the expected movements it could settle. Without line_id: run matching again for every open line (optionally one account).')
                ->scope('write:finance')->can('manage-bank')->covers('BankController@suggest')
                ->args(['line_id' => S::int(), 'account_id' => S::int()])
                ->handle(function (array $a) use ($line) {
                    $matching = app(BankMatching::class);
                    if (isset($a['line_id'])) {
                        $l = $line($a);
                        $candidates = $matching->candidates($l)->load(['channel:id,name', 'landlord:id,code'])->take(80)->values();

                        return Result::ok(['line' => $l, 'suggestion' => $l->suggestion, 'candidates' => $candidates, 'tolerance' => Money::decimal($matching->tolerance(abs(Money::fils($l->amount))))],
                            $candidates->count().' candidate(s).');
                    }
                    $found = BankAccount::where('active', true)->when($a['account_id'] ?? null, fn ($q, $id) => $q->where('id', $id))->get()
                        ->sum(fn (BankAccount $acc) => $matching->suggestForAccount($acc));
                    BankAccount::where('active', true)->get()->each(fn (BankAccount $acc) => app(BankCycles::class)->refreshAccount($acc));

                    return Result::ok(['lines_with_suggestion' => $found], "Matching ran again: {$found} open line(s) now have a suggestion.");
                }),

            Tool::make('confirm_match', 'Confirm what a bank line is, and post it at the bank date. Either accept its suggestion (use_suggestion), or give the expected movements it settles (parts) with any variances, or an explanation (bank charges, owner contribution, refund, suspense, other GL account), or the other side of a transfer between our accounts.')
                ->scope('write:finance')->can('manage-bank')->confirm()->covers('BankController@confirmLine')
                ->args([
                    'line_id!' => S::int(),
                    'use_suggestion' => S::bool('Accept the stored suggestion as it is'),
                    'parts' => S::list(S::object(['expected_id!' => S::int(), 'amount!' => S::money('Positive amount of this line that settles it')])),
                    'variances' => S::list(S::object(['category!' => S::enum(array_keys(BankLineMatch::VARIANCES)), 'amount!' => S::money('Signed, as it affects the line'),
                        'note!' => S::string('', 255), 'expected_id' => S::int(), 'channel_id' => S::int(), 'upload_id' => S::string('Supporting document')]), 'At most 6'),
                    'explanation' => S::object(['category!' => S::enum(array_keys(BankLineMatch::EXPLANATIONS)), 'amount' => S::money('Default: what is left of the line'),
                        'gl_account' => S::string('For "other"', 10), 'landlord_id' => S::int('For owner contributions'), 'channel_id' => S::int(), 'note' => S::string('', 255),
                        'split' => S::list(S::object(['property_id!' => S::int(), 'amount' => S::money('From the invoice. Leave out to share the rest by unit size (sq ft)'), 'note' => S::string('', 255)]), 'For owner_payment: one row per unit, adding up to the line'),
                        'save_rule' => S::string('Remember this narrative pattern for next time', 100), 'upload_id' => S::string()]),
                    'transfer_line_id' => S::int('The other statement\'s line, for a transfer'), 'transfer_account_id' => S::int('The other account, if its statement is not uploaded yet'),
                ])
                ->handle(function (array $a, Call $call) use ($line) {
                    $l = $line($a);
                    $plan = ($a['use_suggestion'] ?? false) ? null : self::plan($l, $a);
                    $confirmed = app(BankMatching::class)->confirm($l, $plan, $call->user);

                    return Result::ok($confirmed->load('matches'), 'Matched and posted at the bank date '.$confirmed->booked_on->format('Y-m-d').'.');
                }),

            Tool::make('rank_reservations_for_line', 'For a money-in bank line: the reservations it is most likely for, best first, scored on the guest name in the narrative, the amount (a card or link surcharge allowed) and the date.')
                ->covers('BankController@review')
                ->args(['line_id!' => S::int(), 'search' => S::string('Guest, booking number or amount', 100)])
                ->handle(function (array $a) use ($line) {
                    $ranked = app(ReservationAllocator::class)->rank($line($a), (string) ($a['search'] ?? ''), 10)->map(fn ($r) => [
                        'expected_id' => $r['movement']->id, 'reservation_id' => $r['movement']->reservation_id, 'description' => $r['movement']->description,
                        'score' => $r['score'], 'open' => Money::decimal($r['remaining']), 'difference' => Money::decimal($r['difference']), 'reasons' => $r['reasons'],
                    ]);

                    return Result::ok($ranked, $ranked->count().' reservation(s) could fit.');
                }),

            Tool::make('allocate_to_reservation', 'Allocate a money-in bank line to one or more reservations (expected movements) and post it at the bank date. A surcharge above the Hostaway total is held on 2470; a shortfall becomes a variance. Without line_id: allocate every open credit whose guest name and amount point at exactly one reservation.')
                ->scope('write:finance')->can('manage-bank')->confirm()->covers('BankController@allocate', 'BankController@allocateConfident')
                ->args(['line_id' => S::int(), 'expected_ids' => S::list(S::int()), 'note' => S::string('', 255)])
                ->handle(function (array $a, Call $call) use ($line) {
                    $allocator = app(ReservationAllocator::class);
                    if (isset($a['line_id'])) {
                        $done = $allocator->allocate($line($a), $a['expected_ids'] ?? [], $call->user, $a['note'] ?? null);

                        return Result::ok($done->load('matches'), 'Allocated and posted at the bank date '.$done->booked_on->format('Y-m-d').'.');
                    }
                    $lines = BankLine::whereNotNull('bank_account_id')->where('status', '!=', 'matched')->where('amount', '>', 0)
                        ->whereHas('cycle', fn ($q) => $q->where('status', '!=', 'locked'))->orderBy('booked_on')->orderBy('id')->get();
                    $result = $allocator->allocateConfident($lines, $call->user);

                    return Result::ok($result, count($result['allocated']).' allocated, '.$result['skipped'].' left for a person.');
                }),

            Tool::make('confirm_suggested_matches', 'Confirm several suggested lines at once, each exactly as suggested. Lines that cannot be confirmed in bulk are listed.')
                ->scope('write:finance')->can('manage-bank')->confirm()->covers('BankController@confirmMany')
                ->args(['line_ids!' => S::list(S::int())])
                ->handle(function (array $a, Call $call) {
                    $lines = BankLine::whereIn('id', $a['line_ids'])->where('status', 'suggested')->orderBy('booked_on')->orderBy('id')->get();
                    $result = app(BankMatching::class)->confirmMany($lines, $call->user);

                    return Result::ok($result, "{$result['confirmed']} confirmed and posted".($result['failed'] ? ', '.count($result['failed']).' need a look.' : '.'));
                }),

            Tool::make('unmatch', 'Undo a confirmed match (open cycle only): its journals are reversed at their original date, never deleted, and the line is open again.')
                ->scope('write:finance')->can('manage-bank')->confirm()->covers('BankController@unmatch')
                ->args(['line_id!' => S::int(), 'reason!' => S::string('', 255)])
                ->handle(fn (array $a, Call $call) => Result::ok(app(BankMatching::class)->unmatch($line($a), $a['reason'], $call->user), 'Match undone; journals reversed; the line is open again.')),

            // ---- Expected movements, rules ---------------------------------------------------------
            Tool::make('list_expected_movements', 'The expected movements register: channel payouts due, landlord payouts, supplier bills, fee transfers, government fees, VAT payments, manual entries.')
                ->covers('BankController@expected')
                ->args(['status' => S::enum(['open', 'matched', 'written_off', 'all'], 'Default open'), 'source' => S::enum(array_keys(ExpectedMovement::SOURCES)), 'channel_id' => S::int(),
                    'landlord_id' => S::int(), 'from' => S::date('Expected from'), 'to' => S::date('Expected to'), 'limit' => S::int('Up to 500')])
                ->handle(function (array $a) {
                    app(ExpectedMovements::class)->sync();
                    $status = $a['status'] ?? 'open';
                    $rows = ExpectedMovement::query()
                        ->when($status === 'open', fn ($q) => $q->open())->when(in_array($status, ['matched', 'written_off'], true), fn ($q) => $q->where('status', $status))
                        ->when($a['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
                        ->when($a['channel_id'] ?? null, fn ($q, $v) => $q->where('channel_id', $v))
                        ->when($a['landlord_id'] ?? null, fn ($q, $v) => $q->where('landlord_id', $v))
                        ->when($a['from'] ?? null, fn ($q, $v) => $q->whereDate('expected_date', '>=', $v))
                        ->when($a['to'] ?? null, fn ($q, $v) => $q->whereDate('expected_date', '<=', $v))
                        ->with(['channel:id,name', 'landlord:id,code'])->orderBy('expected_date')->orderBy('id')->limit(min(500, (int) ($a['limit'] ?? 200)))->get();
                    $reports = app(BankReports::class);

                    return Result::ok(['movements' => $rows, 'forecast' => $reports->forecast(), 'days_to_pay' => $reports->daysToPay(), 'ageing' => $reports->otaAgeing()], $rows->count().' movement(s).');
                }),

            Tool::make('create_expected_movement', 'Add an expected movement by hand (e.g. a known incoming refund), so a bank line can be matched to it.')
                ->scope('write:finance')->can('manage-bank')->covers('BankController@storeExpected')
                ->args(['direction!' => S::enum(['in', 'out']), 'account_type!' => S::enum([BankAccount::CLIENT_MONEY, BankAccount::OPERATING]), 'description!' => S::string('', 255),
                    'reference' => S::string('', 100), 'amount!' => S::money(), 'expected_date!' => S::date(), 'category!' => S::enum(array_keys(BankLineMatch::EXPLANATIONS)),
                    'gl_account' => S::string('', 10), 'landlord_id' => S::int(), 'channel_id' => S::int()])
                ->handle(fn (array $a, Call $call) => Result::ok(app(ExpectedMovements::class)->createManual($a, $call->user), "Added: {$a['description']}.")),

            Tool::make('create_expected_from_line', 'Turn an unexpected bank line into an expected movement (so it can be matched), then run matching for its account.')
                ->scope('write:finance')->can('manage-bank')->covers('BankController@expectFromLine')
                ->args(['line_id!' => S::int(), 'description' => S::string('', 255), 'category' => S::enum(array_keys(BankLineMatch::EXPLANATIONS)), 'gl_account' => S::string('', 10), 'landlord_id' => S::int(), 'channel_id' => S::int()])
                ->handle(function (array $a, Call $call) use ($line) {
                    $l = $line($a);
                    $movement = app(BankMatching::class)->createExpectedFromLine($l, $a, $call->user);
                    app(BankMatching::class)->suggestForAccount($l->account);

                    return Result::ok($movement, 'Added to the expected movements and offered as a match for this line.');
                }),

            Tool::make('write_off_expected', 'Write off an expected receipt that will not arrive: Dr 6900 / Cr 1100. VAT already declared is not touched.')
                ->scope('write:finance')->can('manage-bank')->confirm()->covers('BankController@writeOff')
                ->args(['expected_id!' => S::int(), 'reason!' => S::string('', 255)])
                ->handle(function (array $a, Call $call) {
                    $m = app(ExpectedMovements::class)->writeOff(ExpectedMovement::findOrFail($a['expected_id']), $a['reason'], $call->user);

                    return Result::ok($m, "Written off: {$m->description}.");
                }),

            Tool::make('record_cash_movement', 'Record one cash or crypto movement by hand (there is no statement). Money in is positive, money out negative. It is then matched or explained like a bank line.')
                ->scope('write:finance')->can('manage-bank')->covers('BankController@recordByHand')
                ->args(['account_id!' => S::int('A cash or crypto account'), 'date!' => S::date(), 'amount!' => S::string('Signed AED amount, e.g. "1500.00" or "-80.00"', 15),
                    'description!' => S::string('', 255), 'reference' => S::string('', 100)])
                ->handle(function (array $a, Call $call) {
                    $account = BankAccount::findOrFail($a['account_id']);
                    $line = app(HandRecords::class)->record($account, $a, $call->user);
                    app(BankMatching::class)->suggestForAccount($account);

                    return Result::ok($line->fresh(), "Recorded on {$account->name}.");
                }),

            Tool::make('settle_expected_by_hand', 'A booking (or payout) expected in the bank was paid in cash or crypto: record it on that account and match it in one step. Amount defaults to what is still open.')
                ->scope('write:finance')->can('manage-bank')->covers('BankController@settleByHand')
                ->args(['expected_id!' => S::int(), 'account_id!' => S::int('A cash or crypto account'), 'date!' => S::date(), 'amount' => S::money(), 'note' => S::string('', 120), 'reference' => S::string('', 100)])
                ->handle(function (array $a, Call $call) {
                    $m = ExpectedMovement::findOrFail($a['expected_id']);
                    $line = app(HandRecords::class)->settle($m, BankAccount::findOrFail($a['account_id']), $a, $call->user);

                    return Result::ok($line, "Recorded and matched: {$m->description}.");
                }),

            Tool::make('list_match_rules', 'Learned narrative rules ("CHGS" means bank charges, "DEWA" means utilities), with how often each was used.')
                ->covers('BankController@rules')
                ->handle(fn () => Result::ok(BankMatchRule::orderByDesc('active')->orderByDesc('hits')->orderBy('pattern')->get(), 'Match rules.')),

            Tool::make('save_match_rule', 'Remember a narrative pattern: lines containing it are explained as bank charges, a ledger account, a refund or suspense.')
                ->scope('write:finance')->can('manage-bank')->covers('BankController@storeRule')
                ->args(['pattern!' => S::string('At least 3 letters or digits', 100), 'direction' => S::enum(['in', 'out']), 'category!' => S::enum(['bank_charges', 'refund', 'suspense', 'other']),
                    'gl_account' => S::string('For "other"', 10), 'note' => S::string('', 255)])
                ->handle(fn (array $a, Call $call) => Result::ok(app(BankMatching::class)->saveRule($a, $call->user), "Rule saved: \"{$a['pattern']}\".")),

            Tool::make('toggle_match_rule', 'Switch a match rule on or off.')
                ->scope('write:finance')->can('manage-bank')->covers('BankController@toggleRule')
                ->args(['rule_id!' => S::int()])
                ->handle(function (array $a) {
                    $rule = app(BankMatching::class)->toggleRule(BankMatchRule::findOrFail($a['rule_id']));

                    return Result::ok($rule, $rule->active ? 'Switched on.' : 'Switched off.');
                }),

            // ---- Reports -------------------------------------------------------------------------
            Tool::make('missing_money_report', 'Expected receipts past their ageing threshold (35 days Expedia, 10 days others, by default), with the OTA ageing buckets.')
                ->covers('BankController@missing')
                ->args(['as_of' => S::date()])
                ->handle(function (array $a) {
                    app(ExpectedMovements::class)->sync();
                    $reports = app(BankReports::class);
                    $rows = $reports->missingMoney($a['as_of'] ?? null);

                    return Result::ok(['rows' => $rows, 'total' => Money::decimal($rows->sum(fn ($m) => Money::fils($m->outstanding))), 'ageing' => $reports->otaAgeing($a['as_of'] ?? null)],
                        $rows->count().' missing receipt(s).');
                }),

            Tool::make('bank_variances', 'Confirmed variances in a date range (short payments, FX, bank charges, OTA adjustments, chargebacks), with totals per category.')
                ->covers('BankController@variances')
                ->args(['from' => S::date(), 'to' => S::date()])
                ->handle(function (array $a) {
                    [$from, $to] = self::range($a);
                    $rows = app(BankReports::class)->variances($from, $to);

                    return Result::ok(['rows' => $rows, 'totals' => $rows->groupBy('category')->map(fn ($set) => ['count' => $set->count(), 'amount' => Money::decimal($set->sum(fn ($v) => Money::fils($v->amount)))])],
                        $rows->count()." variance(s) {$from} to {$to}.");
                }),

            Tool::make('bank_report', 'A bank report for a date range: expected-vs-received, ota-ageing, income-audit, missing-money or variances. Rows inline, or as CSV/XLSX.')
                ->covers('BankController@reportsIndex', 'BankController@export')
                ->args(['report!' => S::enum(array_keys(BankReports::REPORTS)), 'from' => S::date(), 'to' => S::date(), 'format' => S::enum(['rows', 'csv', 'xlsx'], 'Default rows')])
                ->handle(function (array $a) {
                    [$from, $to] = self::range($a);
                    $reports = app(BankReports::class);
                    $name = "{$a['report']}_{$from}_to_{$to}";

                    return match ($a['format'] ?? 'rows') {
                        'csv' => Result::ok(app(Uploads::class)->deliver($reports->csv($a['report'], $from, $to), "{$name}.csv", 'text/csv'), "{$name}.csv"),
                        'xlsx' => Result::ok(app(Uploads::class)->deliver($reports->xlsx($a['report'], $from, $to), "{$name}.xlsx", 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'), "{$name}.xlsx"),
                        default => Result::ok($reports->rows($a['report'], $from, $to), BankReports::REPORTS[$a['report']]." {$from} to {$to}."),
                    };
                }),

            Tool::make('bank_reconciliation_report', 'The bank reconciliation statement of one account for a period (ledger vs bank, line by line): figures inline, or as PDF/XLSX.')
                ->covers('BankController@statement')
                ->args(['account_id!' => S::int(), 'from!' => S::date(), 'to!' => S::date(), 'format' => S::enum(['data', 'pdf', 'xlsx'], 'Default data')])
                ->handle(function (array $a) {
                    $account = BankAccount::findOrFail($a['account_id']);
                    $reports = app(BankReports::class);
                    $name = 'bank-reconciliation_'.str($account->name)->slug()."_{$a['from']}_to_{$a['to']}";

                    return match ($a['format'] ?? 'data') {
                        'pdf' => Result::ok(app(Uploads::class)->deliver($reports->reconciliationPdf($account, $a['from'], $a['to']), "{$name}.pdf", 'application/pdf'), "{$name}.pdf"),
                        'xlsx' => Result::ok(app(Uploads::class)->deliver($reports->reconciliationXlsx($account, $a['from'], $a['to']), "{$name}.xlsx", 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'), "{$name}.xlsx"),
                        default => Result::ok($reports->reconciliation($account, $a['from'], $a['to']), "Reconciliation of {$account->name}."),
                    };
                }),
        ];
    }

    /** The plan BankMatching::confirm() takes, built from the tool's arguments the way the screen builds it from the form. */
    private static function plan(BankLine $line, array $a): array
    {
        $total = Money::fils($line->amount);
        $sign = $total > 0 ? 1 : -1;
        $uploads = app(Uploads::class);
        $file = fn (?string $id) => $id ? $uploads->find($id)->asUploadedFile() : null;

        $plan = ['parts' => [], 'variances' => [], 'explanations' => []];
        foreach ($a['parts'] ?? [] as $p) {
            $plan['parts'][] = ['expected_id' => (int) $p['expected_id'], 'amount' => $sign * abs(Money::fils($p['amount']))];
        }
        foreach ($a['variances'] ?? [] as $v) {
            $plan['variances'][] = ['category' => $v['category'], 'amount' => Money::fils($v['amount']), 'note' => $v['note'], 'expected_id' => $v['expected_id'] ?? null,
                'channel_id' => $v['channel_id'] ?? null, 'attachment' => $file($v['upload_id'] ?? null)];
        }
        $explain = $a['explanation'] ?? null;
        if (($explain['category'] ?? null) === 'transfer' || isset($a['transfer_line_id']) || isset($a['transfer_account_id'])) {
            $plan['transfer_line_id'] = $a['transfer_line_id'] ?? null;
            $plan['transfer_account_id'] = $a['transfer_account_id'] ?? null;
        } elseif (($explain['category'] ?? null) === 'owner_payment') {
            $rows = $explain['split'] ?? [];
            $rest = abs($total) - array_sum(array_map(fn ($row) => isset($row['amount']) ? abs(Money::fils($row['amount'])) : 0, $rows));
            $blank = array_values(array_map(fn ($row) => (int) $row['property_id'], array_filter($rows, fn ($row) => ! isset($row['amount']))));
            $bySize = $blank && $rest > 0 ? BankMatching::splitBySize($rest, $blank) : [];
            foreach ($rows as $row) {
                $value = isset($row['amount']) ? abs(Money::fils($row['amount'])) : ($bySize[(int) $row['property_id']] ?? 0);
                $plan['explanations'][] = ['category' => 'owner_payment', 'property_id' => $row['property_id'], 'amount' => $sign * $value,
                    'note' => ($row['note'] ?? null) ?: ($explain['note'] ?? ''), 'attachment' => $file($explain['upload_id'] ?? null)];
            }
        } elseif ($explain !== null) {
            $rest = $total - array_sum(array_column($plan['parts'], 'amount')) - array_sum(array_column($plan['variances'], 'amount'));
            $plan['explanations'][] = ['amount' => isset($explain['amount']) ? Money::fils($explain['amount']) : $rest, 'attachment' => $file($explain['upload_id'] ?? null)]
                + array_diff_key($explain, ['amount' => 1, 'upload_id' => 1]);
        }
        if ($plan['parts'] === [] && $plan['variances'] === [] && $plan['explanations'] === [] && ! array_key_exists('transfer_line_id', $plan)) {
            throw new ToolError('Say what the line is: use_suggestion, parts, an explanation or a transfer.');
        }

        return $plan;
    }

    private static function report(BankCycle $cycle): array
    {
        $report = app(BankCycles::class)->report($cycle);
        foreach (['opening', 'closing', 'movement', 'statement_opening', 'statement_closing', 'money_in', 'money_out'] as $key) {
            if (isset($report['figures'][$key])) {
                $report['figures'][$key] = Money::decimal($report['figures'][$key]);
            }
        }

        return $report;
    }

    /** @return array{0: string, 1: string} */
    private static function range(array $a): array
    {
        $from = $a['from'] ?? Dubai::today()->startOfMonth()->toDateString();
        $to = $a['to'] ?? Dubai::today()->endOfMonth()->toDateString();

        return $from <= $to ? [$from, $to] : [$to, $from];
    }
}
