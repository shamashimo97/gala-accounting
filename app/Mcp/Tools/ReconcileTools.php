<?php

namespace App\Mcp\Tools;

use App\Mcp\Call;
use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Mcp\Uploads;
use App\Models\BankLine;
use App\Models\CleaningCharge;
use App\Models\DtcmRemittance;
use App\Models\Landlord;
use App\Models\RecurringExpenseRule;
use App\Models\Reservation;
use App\Services\Expenses\RecurringExpenses;
use App\Services\Reconciliation\CleaningReconciliation;
use App\Services\Reconciliation\OwnerPayoutReconciliation;
use App\Services\Reconciliation\TourismDirhamReconciliation;
use App\Support\Dubai;
use App\Support\Money;

/** Tourism Dirham against DTCM, owner payout cycles (15th–14th), cleaning per reservation, recurring bills by month. */
final class ReconcileTools
{
    /** @return list<Tool> */
    public static function tools(): array
    {
        $d = fn (int $fils) => Money::decimal($fils);

        return [
            Tool::make('tourism_dirham_report', 'Tourism Dirham and municipality fees collected per month (and per property) against DTCM payments with proofs. Surplus = owed to DTCM, deficit = overpaid. Lists bank payments with no proof and proofs with no bank payment.')
                ->covers('ReconcileController@tourismDirham')
                ->args(['from' => S::month(), 'to' => S::month(), 'basis' => S::enum(['check_in', 'check_out'], 'Month of the stay by check-in (default) or check-out')])
                ->handle(function (array $a) use ($d) {
                    $td = app(TourismDirhamReconciliation::class);
                    $td->linkAll();
                    $r = $td->report($a['from'] ?? Dubai::today()->subMonths(5)->format('Y-m'), $a['to'] ?? Dubai::today()->format('Y-m'), $a['basis'] ?? 'check_in');

                    return Result::ok([
                        'basis' => $r['basis'], 'opening' => $d($r['opening']),
                        'periods' => array_map(fn ($p) => [
                            'period' => $p['period'], 'reservations' => $p['reservations'], 'tourism_dirham' => $d($p['collected']['tourism_dirham']),
                            'municipality_fee' => $d($p['collected']['municipality_fee']), 'collected' => $d($p['collected']['total']), 'remitted' => $d($p['remitted']),
                            'position' => $d($p['position']), 'running' => $d($p['running']), 'status' => $p['status'],
                            'properties' => array_map(fn ($row) => ['property' => $row['property'], 'collected' => $d($row['collected']), 'remitted' => $d($row['remitted']), 'position' => $d($row['position'])], $r['properties'][$p['period']]['rows']),
                            'paid_for_all_properties' => $d($r['properties'][$p['period']]['unsplit']),
                        ], $r['periods']),
                        'totals' => array_map($d, $r['totals']),
                        'bank_payments_without_proof' => array_map(fn ($e) => ['entry' => $e['ref'], 'date' => $e['date'], 'amount' => $d($e['amount'])], $r['unproven']),
                        'proofs_without_bank_payment' => array_map(fn ($x) => ['id' => $x->id, 'ref' => $x->ref, 'period' => $x->period, 'paid_on' => $x->paid_on->toDateString(), 'amount' => $x->amount], $r['unbanked']),
                    ], 'Tourism Dirham position '.$d($r['totals']['closing']).' ('.($r['totals']['closing'] >= 0 ? 'surplus' : 'deficit').').');
                }),

            Tool::make('record_dtcm_payment', 'Monthly DTCM upload: a Tourism Dirham / govt fee payment to DTCM with its proof, or a month DTCM waived with its notice (kind waiver), for a month and one property or all. A bank payment posts nothing and ties to the bank line; a card payment (method card with bank_account_id, or owner for the owner\'s personal card) is posted: Dr 2100, Cr the card or 3000.')
                ->scope('write:finance')->can('record-payouts')->covers('ReconcileController@storeRemittance')
                ->args(['upload_id!' => S::string('The DTCM receipt or waiver notice'), 'kind' => S::enum(['payment', 'waiver']), 'method' => S::enum(array_keys(TourismDirhamReconciliation::METHODS)),
                    'bank_account_id' => S::int('The company card, for method card'), 'period!' => S::month('Month of stays the payment covers'), 'property_id' => S::int('Leave out for all properties'),
                    'amount' => S::money('Required for a payment'), 'paid_on!' => S::date(), 'reference' => S::string('DTCM payment reference (required for a payment)', 100), 'notes' => S::string('', 255)])
                ->handle(function (array $a) {
                    $r = app(TourismDirhamReconciliation::class)->record(array_intersect_key($a, array_flip(['kind', 'method', 'bank_account_id', 'period', 'property_id', 'amount', 'paid_on', 'reference', 'notes'])),
                        app(Uploads::class)->find($a['upload_id'])->asUploadedFile());

                    return Result::ok($r, "{$r->ref} recorded".($r->journal_entry_id ? ' and tied to the bank payment.' : '; no bank payment to tie to yet.'));
                }),

            Tool::make('link_dtcm_payment', 'Tie a recorded DTCM payment to a specific payment out of 2100 in the ledger.')
                ->scope('write:finance')->can('record-payouts')->covers('ReconcileController@linkRemittance')
                ->args(['remittance_id!' => S::int(), 'journal_entry_id!' => S::int()])
                ->handle(function (array $a) {
                    $r = DtcmRemittance::findOrFail($a['remittance_id']);
                    $entry = app(TourismDirhamReconciliation::class)->link($r, $a['journal_entry_id']);

                    return Result::ok($r->fresh(), "{$r->ref} tied to {$entry?->ref}.");
                }),

            Tool::make('reverse_dtcm_payment', 'Reverse a DTCM payment recorded in error. It is kept, marked reversed.')
                ->scope('write:finance')->can('record-payouts')->covers('ReconcileController@reverseRemittance')
                ->args(['remittance_id!' => S::int(), 'reason!' => S::string('', 255)])
                ->handle(function (array $a) {
                    $r = app(TourismDirhamReconciliation::class)->reverse(DtcmRemittance::findOrFail($a['remittance_id']), $a['reason']);

                    return Result::ok($r, "{$r->ref} reversed.");
                }),

            Tool::make('owner_payout_cycles', 'Owner payouts on the 15th–14th cycle (paid on the 15th): owed, paid and the difference that should be zero, for every owner in one cycle, or every cycle of one owner.')
                ->covers('ReconcileController@ownerPayouts', 'ReconcileController@ownerPayoutsLandlord')
                ->args(['cycle' => S::month('The month the cycle starts in (2026-11 = 15 Nov – 14 Dec). Default: the last cycle paid.'), 'landlord_id' => S::int('One owner, every cycle')])
                ->handle(function (array $a) use ($d) {
                    $recon = app(OwnerPayoutReconciliation::class);
                    $row = fn (array $c) => ['cycle' => $c['key'], 'from' => $c['start']->toDateString(), 'to' => $c['end']->toDateString(), 'pay_day' => $c['pay_day']->toDateString(),
                        'carried' => $d($c['carried']), 'earned' => $d($c['earned']), 'owed' => $d($c['owed']), 'paid' => $d($c['paid']), 'difference' => $d($c['difference']), 'status' => $c['status'],
                        'payouts' => array_map(fn ($p) => ['date' => $p['date'], 'amount' => $d($p['amount']), 'ref' => $p['ref']], $c['payouts'])];

                    if (isset($a['landlord_id'])) {
                        $landlord = Landlord::findOrFail($a['landlord_id']);

                        return Result::ok(['landlord' => $landlord->code, 'cycles' => array_map($row, $recon->cycles($landlord))], "Payout cycles for {$landlord->code}.");
                    }

                    [$current] = OwnerPayoutReconciliation::cycleOf(Dubai::today());
                    $s = $recon->summary($a['cycle'] ?? $current->subMonthNoOverflow()->format('Y-m'));

                    return Result::ok([
                        'cycle' => $s['key'], 'pay_day' => $s['pay_day']->toDateString(),
                        'owners' => array_map(fn ($r) => ['landlord' => $r['landlord']->code] + $row($r), $s['rows']),
                        'totals' => ['owed' => $d($s['totals']['owed']), 'paid' => $d($s['totals']['paid']), 'difference' => $d($s['totals']['difference']), 'flagged' => $s['totals']['flagged']],
                    ], "Cycle {$s['key']}: net ".$d($s['totals']['difference']).", {$s['totals']['flagged']} owner(s) flagged.");
                }),

            Tool::make('cleaning_check', 'Per reservation (by check-out month): cleaning fee collected against what the cleaning company charged, with differences flagged; plus unmatched charges and the month\'s self-billed invoice.')
                ->covers('ReconcileController@cleaning')
                ->args(['month!' => S::month()])
                ->handle(function (array $a) use ($d) {
                    $r = app(CleaningReconciliation::class)->report($a['month']);

                    return Result::ok([
                        'month' => $r['month'],
                        'rows' => array_map(fn ($x) => ['reservation_id' => $x['reservation']->id, 'hostaway_reservation_id' => $x['reservation']->hostaway_reservation_id,
                            'check_out' => $x['reservation']->check_out->toDateString(), 'property' => $x['property'], 'collected' => $d($x['collected']), 'charged' => $d($x['charged']),
                            'difference' => $d($x['difference']), 'status' => $x['status']], $r['rows']),
                        'unmatched' => $r['unmatched']->map(fn (CleaningCharge $c) => ['id' => $c->id, 'date' => $c->service_date->toDateString(), 'amount' => $c->amount, 'reference' => $c->reference, 'note' => $c->notes])->all(),
                        'totals' => ['collected' => $d($r['totals']['collected']), 'charged' => $d($r['totals']['charged']), 'unmatched' => $d($r['totals']['unmatched']), 'difference' => $d($r['totals']['difference']), 'flagged' => $r['totals']['flagged']],
                        'paid_from_bank' => ['bank_words' => $r['bank']['pattern'], 'paid_in_month' => $d($r['bank']['paid_in_month']), 'paid_to_date' => $d($r['bank']['paid_to_date']),
                            'collected_to_date' => $d($r['bank']['collected_to_date']), 'position' => $d($r['bank']['position'])],
                        'self_billed' => $r['self_billed']->map(fn ($e) => ['ref' => $e->ref, 'gross' => $e->gross, 'status' => $e->status, 'paid_on' => $e->paid_on?->toDateString()])->all(),
                    ], "{$r['label']}: collected ".$d($r['totals']['collected']).', charged '.$d($r['totals']['charged']).", {$r['totals']['flagged']} stay(s) flagged.");
                }),

            Tool::make('import_cleaning_job_list', 'Import the cleaning company\'s job list (CSV or Excel upload): reservation, date, amount, reference, property. Rows are matched to reservations; the same job twice is added once.')
                ->scope('write:finance')->can('record-payouts')->covers('ReconcileController@importCleaning')
                ->args(['upload_id!' => S::string()])
                ->handle(function (array $a, Call $call) {
                    $r = app(CleaningReconciliation::class)->import(app(Uploads::class)->find($a['upload_id'])->asUploadedFile(), $call->user->id);

                    return Result::ok($r, "{$r['added']} charge(s) added, {$r['matched']} matched, {$r['unmatched']} not matched, {$r['skipped']} skipped.");
                }),

            Tool::make('add_cleaning_charge', 'Add what the cleaning company charged for one reservation\'s clean.')
                ->scope('write:finance')->can('record-payouts')->covers('ReconcileController@storeCleaningCharge')
                ->args(['reservation_id!' => S::int(), 'amount!' => S::money(), 'service_date' => S::date(), 'reference' => S::string('', 100), 'notes' => S::string('', 255)])
                ->handle(function (array $a, Call $call) {
                    $c = app(CleaningReconciliation::class)->add(Reservation::findOrFail($a['reservation_id']), $a, $call->user->id);

                    return Result::ok($c, 'Cleaning charge added.');
                }),

            Tool::make('match_cleaning_charge', 'Point an unmatched cleaning charge at a reservation (Hostaway id or channel confirmation code).')
                ->scope('write:finance')->can('record-payouts')->covers('ReconcileController@assignCleaningCharge')
                ->args(['charge_id!' => S::int(), 'reservation!' => S::string('', 60)])
                ->handle(fn (array $a) => Result::ok(app(CleaningReconciliation::class)->assign(CleaningCharge::findOrFail($a['charge_id']), $a['reservation']), 'Charge matched.')),

            Tool::make('set_cleaning_company_bank_words', 'Set the words that identify payments to the cleaning company on the bank statement (e.g. KALYANI).')
                ->scope('write:finance')->can('record-payouts')->covers('ReconcileController@cleaningBankWords')
                ->args(['bank_pattern!' => S::string('5+ letters', 100)])
                ->handle(fn (array $a) => Result::ok(app(CleaningReconciliation::class)->setBankWords($a['bank_pattern']), 'Bank words saved.')),

            Tool::make('remove_cleaning_charge', 'Take a cleaning charge out of the reconciliation (entered in error). It is kept, marked void.')
                ->scope('write:finance')->can('record-payouts')->covers('ReconcileController@voidCleaningCharge')
                ->args(['charge_id!' => S::int()])
                ->handle(function (array $a) {
                    app(CleaningReconciliation::class)->void($charge = CleaningCharge::findOrFail($a['charge_id']));

                    return Result::ok($charge->fresh(), 'Charge removed.');
                }),

            Tool::make('recurring_bills_month', 'Each recurring bill for a month: paid, in the bank but not booked, booked, due, overdue or upcoming; plus repeating payees found on the bank statement that have no rule yet.')
                ->args(['month' => S::month()])
                ->handle(function (array $a) use ($d) {
                    $recurring = app(RecurringExpenses::class);
                    $m = $recurring->month($a['month'] ?? Dubai::today()->format('Y-m'));

                    return Result::ok([
                        'month' => $m['month'],
                        'bills' => array_map(fn ($r) => ['rule_id' => $r['rule']->id, 'payee' => $r['rule']->supplier->name, 'due' => $r['due']->toDateString(), 'amount' => $d($r['amount']),
                            'state' => $r['state'], 'expense' => $r['expense']?->ref, 'bank_line_id' => $r['line']?->id, 'invoice_missing' => $r['invoice_missing']], $m['rows']),
                        'found_on_bank' => array_values(array_map(fn ($x) => ['name' => $x['name'], 'bank_words' => $x['pattern'], 'months' => $x['months'], 'amount' => $d($x['amount']), 'day' => $x['day'], 'account' => $x['account']],
                            array_filter($recurring->detect(), fn ($x) => $x['rule'] === null))),
                    ], "{$m['label']}: ".$d($m['totals']['paid']).' paid of '.$d($m['totals']['expected']).", {$m['totals']['open']} open.");
                }),

            Tool::make('mark_recurring_bill_paid', 'Book a recurring bill for a month (if not booked) and record that it was paid, in one step. The invoice can follow.')
                ->scope('write:finance')->can('manage-expenses')->covers('ExpenseController@markRecurringPaid')
                ->args(['rule_id!' => S::int(), 'month!' => S::month(), 'paid_on!' => S::date(), 'amount' => S::money('Default: the rule\'s amount'), 'reference' => S::string('', 100),
                    'bank_account_id' => S::int('Default: the combined account'), 'upload_id' => S::string('The invoice, if there is one')])
                ->handle(function (array $a, Call $call) {
                    $file = isset($a['upload_id']) ? app(Uploads::class)->find($a['upload_id'])->asUploadedFile() : null;
                    $e = app(RecurringExpenses::class)->markPaid(RecurringExpenseRule::findOrFail($a['rule_id']), $a['month'], $a, $file, $call->user);

                    return Result::ok($e, "{$e->ref} marked paid on ".$e->paid_on->format('d M Y').'.');
                }),

            Tool::make('book_recurring_bills_from_bank', 'Book recurring bills at the bank amount and match their bank lines: one (rule_id + bank_line_id) or every one found from a month on.')
                ->scope('write:finance')->can('manage-expenses')->ownTransactions()->covers('ExpenseController@bookRecurringFromBank', 'ExpenseController@bookAllRecurringFromBank')
                ->args(['rule_id' => S::int(), 'bank_line_id' => S::int(), 'from' => S::month('With no rule_id: first month to book')])
                ->handle(function (array $a, Call $call) {
                    $recurring = app(RecurringExpenses::class);
                    if (isset($a['rule_id'], $a['bank_line_id'])) {
                        $e = $recurring->bookFromBank(RecurringExpenseRule::findOrFail($a['rule_id']), BankLine::findOrFail($a['bank_line_id']), $call->user);

                        return Result::ok($e, "{$e->ref} booked and matched.");
                    }
                    $done = $recurring->bookAllFromBank($call->user, $a['from'] ?? null);

                    return Result::ok($done, count(array_filter($done, fn ($x) => ! $x['error'])).' bill(s) booked from the bank.');
                }),

            Tool::make('add_recurring_bill_from_bank', 'Set up a monthly bill for a payee found on the bank statement: name, bank words, amount, due day, expense account, VAT treatment (confirm VAT with the Owner).')
                ->scope('write:finance')->can('manage-expenses')->covers('ExpenseController@storeDetectedRecurring')
                ->args(['name!' => S::string('', 255), 'pattern!' => S::string('Words on the bank statement, 5+ letters', 100), 'amount!' => S::money(), 'day!' => S::int('Due day, 1–28'),
                    'account!' => S::string('Expense account code', 10), 'vat_treatment!' => S::string(), 'country' => S::string('ISO code of the supplier', 2), 'first_month' => S::month()])
                ->handle(function (array $a, Call $call) {
                    $rule = app(RecurringExpenses::class)->createRule($a, $call->user);

                    return Result::ok($rule, "Monthly bill set up: {$rule->description}.");
                }),

            Tool::make('set_recurring_bill_matching', 'Set a recurring bill\'s due day and the words that find it on the bank statement.')
                ->scope('write:finance')->can('manage-expenses')->covers('ExpenseController@updateRecurringMatching')
                ->args(['rule_id!' => S::int(), 'due_day' => S::int('1–28'), 'bank_pattern' => S::string('5+ letters', 100)])
                ->handle(function (array $a) {
                    $rule = RecurringExpenseRule::findOrFail($a['rule_id']);
                    if ((isset($a['due_day']) && ($a['due_day'] < 1 || $a['due_day'] > 28)) || (isset($a['bank_pattern']) && mb_strlen(trim($a['bank_pattern'])) < 5)) {
                        throw new ToolError('The due day is 1 to 28, and the bank words at least five letters.');
                    }
                    $rule->update(['due_day' => $a['due_day'] ?? $rule->due_day, 'bank_pattern' => isset($a['bank_pattern']) ? mb_strtoupper(trim($a['bank_pattern'])) : $rule->bank_pattern]);

                    return Result::ok($rule, 'Recurring bill updated.');
                }),
        ];
    }
}
