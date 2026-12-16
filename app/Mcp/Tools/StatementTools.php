<?php

namespace App\Mcp\Tools;

use App\Mcp\Call;
use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Mcp\Uploads;
use App\Models\Landlord;
use App\Models\OwnerExpense;
use App\Models\Payout;
use App\Models\Property;
use App\Models\PropertyStatement;
use App\Models\Reservation;
use App\Models\Statement;
use App\Services\Ledger\LedgerReports;
use App\Services\Ledger\MoneyMovements;
use App\Services\Statements\OwnerExpenseService;
use App\Services\Statements\PayoutService;
use App\Services\Statements\PropertyStatementService;
use App\Services\Statements\StatementService;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/** Owner statements (draft → final → locked) and money out: landlord payouts, channel receipts, government fees. */
final class StatementTools
{
    /** @return list<Tool> */
    public static function tools(): array
    {
        $statement = fn (array $a) => Statement::findOrFail($a['statement_id']);

        return [
            Tool::make('list_statements', 'Every landlord for one month: opening balance, owner share, paid out, closing, and the statement\'s state.')
                ->covers('StatementController@index')
                ->args(['period' => S::month('Default: last month')])
                ->handle(function (array $a) {
                    $period = $a['period'] ?? Dubai::today()->subMonthNoOverflow()->format('Y-m');
                    $service = app(StatementService::class);
                    $existing = Statement::where('period', $period)->get()->keyBy('landlord_id');
                    $rows = Landlord::orderBy('code')->get()->map(function (Landlord $l) use ($service, $period, $existing) {
                        $data = $service->build($l, $period);

                        return ['landlord_id' => $l->id, 'landlord_code' => $l->code, 'landlord' => $l->legal_name,
                            'statement' => $existing->get($l->id)?->only(['id', 'number', 'status']),
                            'opening' => $data['opening'], 'owner_share' => $data['totals']['owner_share'], 'paid_out' => $data['paid_out'], 'closing' => $data['closing']];
                    });

                    return Result::ok(['period' => $period, 'landlords' => $rows], $rows->count()." landlords for {$period}.");
                }),

            Tool::make('get_statement', 'A landlord\'s statement for a month: reservations, OTA charges, government fees, management fee, owner share, payouts, closing balance. Opens a draft if none exists yet.')
                ->covers('StatementController@show')
                ->args(['landlord_id!' => S::int(), 'period!' => S::month()])
                ->handle(function (array $a) {
                    $landlord = Landlord::findOrFail($a['landlord_id']);
                    $service = app(StatementService::class);
                    $record = $service->open($landlord, $a['period']);
                    $frozen = $record->data();

                    return Result::ok([
                        'statement' => $record->only(['id', 'number', 'status', 'period', 'finalised_at', 'locked_at']),
                        'figures' => $frozen ?? $service->build($landlord, $a['period']),
                        'matches_ledger' => $service->matchesLedger($record),
                    ], "{$record->number} ({$record->status}).");
                }),

            Tool::make('get_statement_pdf', 'The PDF of a final or locked statement.')
                ->covers('StatementController@pdf')
                ->args(['statement_id!' => S::int()])
                ->handle(function (array $a) use ($statement) {
                    $s = $statement($a);
                    if (! $s->pdf_path || ! Storage::disk('documents')->exists($s->pdf_path)) {
                        throw new ToolError('This statement has no PDF yet: it is made when the statement is finalised.');
                    }

                    return Result::ok(app(Uploads::class)->deliver(Storage::disk('documents')->get($s->pdf_path), $s->number.'.pdf', 'application/pdf'), $s->number.'.');
                }),

            Tool::make('finalise_statement', 'Freeze a statement\'s figures and make its PDF.')
                ->scope('write:finance')->can('manage-statements')->confirm()->covers('StatementController@finalise')
                ->args(['statement_id!' => S::int()])
                ->handle(fn (array $a, Call $call) => Result::ok(app(StatementService::class)->finalise($statement($a), $call->user), 'Final. Figures frozen, PDF ready.')),

            Tool::make('reopen_statement', 'Send a final statement back to draft (not a locked one).')
                ->scope('write:finance')->can('manage-statements')->confirm()->covers('StatementController@reopen')
                ->args(['statement_id!' => S::int(), 'reason!' => S::string('', 255)])
                ->handle(fn (array $a) => Result::ok(app(StatementService::class)->reopen($statement($a), $a['reason']), 'Back in draft.')),

            Tool::make('lock_statement', 'Lock a final statement: nothing more can be posted to that landlord in that month.')
                ->scope('write:finance')->can('manage-statements')->confirm()->covers('StatementController@lock')
                ->args(['statement_id!' => S::int()])
                ->handle(fn (array $a, Call $call) => Result::ok(app(StatementService::class)->lock($statement($a), $call->user), 'Locked.')),

            Tool::make('list_property_statements', 'Every property for one calendar month: reservations, nights, revenue, management fee, owner share (pro rata by night), owner share still to come, Hostaway check and status.')
                ->covers('PropertyStatementController@index')
                ->args(['period' => S::month('Default: last month'), 'landlord_id' => S::int()])
                ->handle(function (array $a) {
                    $period = $a['period'] ?? Dubai::today()->subMonthNoOverflow()->format('Y-m');
                    $service = app(PropertyStatementService::class);
                    $existing = PropertyStatement::where('period', $period)->get()->keyBy('property_id');
                    $rows = $service->propertiesFor($period)->when($a['landlord_id'] ?? null, fn ($c, $id) => $c->where('landlord_id', $id))->values()
                        ->map(function (Property $p) use ($service, $period, $existing) {
                            $record = $existing->get($p->id);
                            $data = $record?->data() ?? $service->build($p, $period);

                            return ['property_id' => $p->id, 'property' => $p->official_name, 'landlord_code' => $p->landlord->code,
                                'statement' => $record?->only(['id', 'number', 'status', 'differences', 'reconciled_at']),
                                'kpis' => $data['kpis'], 'totals' => $data['totals'], 'still_to_come' => $data['future_totals']];
                        });

                    return Result::ok(['period' => $period, 'properties' => $rows], $rows->count()." properties for {$period}.");
                }),

            Tool::make('get_property_statement', 'A property\'s owner statement for a calendar month: every reservation (cancelled included) with nights in the month and pro rata figures, totals, what is still to come from existing bookings, the owner\'s account, and the last Hostaway reconciliation.')
                ->covers('PropertyStatementController@show')
                ->args(['property_id!' => S::int(), 'period!' => S::month()])
                ->handle(function (array $a) {
                    $service = app(PropertyStatementService::class);
                    $record = $service->open(Property::findOrFail($a['property_id']), $a['period']);

                    return Result::ok([
                        'statement' => $record->only(['id', 'number', 'status', 'period', 'differences', 'reconciled_at', 'finalised_at']),
                        'reconciliation' => $record->reconciliation,
                        'figures' => $record->data() ?? $service->build($record->property, $a['period']),
                    ], "{$record->number} ({$record->status}).");
                }),

            Tool::make('get_property_statement_pdf', 'The PDF of a final property statement.')
                ->covers('PropertyStatementController@pdf')
                ->args(['statement_id!' => S::int()])
                ->handle(function (array $a) {
                    $s = PropertyStatement::findOrFail($a['statement_id']);
                    if (! $s->pdf_path || ! Storage::disk('documents')->exists($s->pdf_path)) {
                        throw new ToolError('This statement has no PDF yet: it is made when the statement is finalised.');
                    }

                    return Result::ok(app(Uploads::class)->deliver(Storage::disk('documents')->get($s->pdf_path), $s->number.'.pdf', 'application/pdf'), $s->number.'.');
                }),

            Tool::make('reconcile_property_statement', 'Re-pull Hostaway for a property-month (or every property when property_id is left out), compare with the books, flag differences, and finalise each statement whose month has ended and that is clean.')
                ->scope('write:finance')->can('manage-statements')->confirm()->covers('PropertyStatementController@generate', 'PropertyStatementController@generateAll')
                ->args(['period!' => S::month(), 'property_id' => S::int()])
                ->handle(function (array $a, Call $call) {
                    $service = app(PropertyStatementService::class);
                    $properties = isset($a['property_id']) ? Property::whereKey($a['property_id'])->get() : $service->propertiesFor($a['period']);
                    $done = $properties->map(fn (Property $p) => $service->generate($p, $a['period'], 'user', $call->user)->only(['id', 'number', 'status', 'differences', 'owner_share', 'future_owner_share', 'reconciliation']));

                    return Result::ok(['statements' => $done], $done->count().' property statements reconciled.');
                }),

            Tool::make('finalise_property_statement', 'Freeze a property statement\'s figures and make its PDF (month must have ended).')
                ->scope('write:finance')->can('manage-statements')->confirm()->covers('PropertyStatementController@finalise')
                ->args(['statement_id!' => S::int()])
                ->handle(fn (array $a, Call $call) => Result::ok(app(PropertyStatementService::class)->finalise(PropertyStatement::findOrFail($a['statement_id']), $call->user), 'Final. Figures frozen, PDF ready.')),

            Tool::make('reopen_property_statement', 'Send a final property statement back to draft.')
                ->scope('write:finance')->can('manage-statements')->confirm()->covers('PropertyStatementController@reopen')
                ->args(['statement_id!' => S::int(), 'reason!' => S::string('', 255)])
                ->handle(fn (array $a) => Result::ok(app(PropertyStatementService::class)->reopen(PropertyStatement::findOrFail($a['statement_id']), $a['reason']), 'Back in draft.')),

            Tool::make('list_owner_expenses', 'Owner expenses and extras for a month (Hostaway "Expenses & Extras" or entered here). Negative amounts are deducted from the owner, positive are added. They go on property statements only, never the ledger.')
                ->covers('OwnerExpenseController@index')
                ->args(['month' => S::month('Default: this month'), 'property_id' => S::int()])
                ->handle(function (array $a) {
                    $from = CarbonImmutable::parse(($a['month'] ?? Dubai::today()->format('Y-m')).'-01');
                    $property = isset($a['property_id']) ? Property::findOrFail($a['property_id']) : null;
                    $rows = OwnerExpense::whereBetween('expense_date', [$from->toDateString(), $from->endOfMonth()->toDateString()])
                        ->when($property, fn ($q) => $q->forProperty($property))->orderBy('expense_date')->get()
                        ->map(fn (OwnerExpense $e) => $e->only(['id', 'hostaway_expense_id', 'hostaway_listing_id', 'property_id', 'concept', 'category', 'amount', 'source', 'excluded', 'excluded_reason', 'hidden_in_hostaway'])
                            + ['date' => $e->expense_date->format('Y-m-d'), 'resolved_property_id' => $e->resolvedProperty()?->id]);

                    return Result::ok(['expenses' => $rows], $rows->count().' owner expenses and extras.');
                }),

            Tool::make('pull_owner_expenses', 'Read every expense and extra from Hostaway "Expenses & Extras" and store new or changed ones.')
                ->scope('write:finance')->can('manage-statements')->covers('OwnerExpenseController@pull')
                ->handle(fn () => Result::ok(app(OwnerExpenseService::class)->pull(), 'Hostaway expenses pulled.')),

            Tool::make('add_owner_expense', 'Add an owner expense (deducted) or extra (added) that is not in Hostaway, for a property statement.')
                ->scope('write:finance')->can('manage-statements')->confirm()->covers('OwnerExpenseController@store')
                ->args(['property_id!' => S::int(), 'expense_date!' => S::date(), 'kind!' => S::string('expense or extra', 10), 'amount!' => S::money(), 'concept!' => S::string('', 255), 'category' => S::string('', 100)])
                ->handle(fn (array $a, Call $call) => Result::ok(app(OwnerExpenseService::class)->create($a, $call->user), 'Added to the owner statement.')),

            Tool::make('exclude_owner_expense', 'Keep an owner expense off the statements (exclude=true, reason required) or put it back (exclude=false).')
                ->scope('write:finance')->can('manage-statements')->confirm()->covers('OwnerExpenseController@exclude')
                ->args(['expense_id!' => S::int(), 'exclude!' => S::bool(), 'reason' => S::string('', 255)])
                ->handle(fn (array $a, Call $call) => Result::ok(app(OwnerExpenseService::class)->exclude(OwnerExpense::findOrFail($a['expense_id']), (bool) $a['exclude'], $a['reason'] ?? null, $call->user), 'Updated.')),

            Tool::make('assign_owner_expense', 'Put an owner expense on a property (when Hostaway has no or the wrong listing); leave property_id out to go back to the listing.')
                ->scope('write:finance')->can('manage-statements')->covers('OwnerExpenseController@assign')
                ->args(['expense_id!' => S::int(), 'property_id' => S::int()])
                ->handle(fn (array $a) => Result::ok(app(OwnerExpenseService::class)->assign(OwnerExpense::findOrFail($a['expense_id']), isset($a['property_id']) ? Property::findOrFail($a['property_id']) : null), 'Assigned.')),

            Tool::make('landlord_balance', 'What Gala holds for a landlord now and what can be paid out (expected deductions held back).')
                ->covers('PayoutController@create')
                ->args(['landlord_id!' => S::int()])
                ->handle(function (array $a) {
                    $landlord = Landlord::findOrFail($a['landlord_id']);

                    return Result::ok(app(StatementService::class)->position($landlord), "{$landlord->code} position.");
                }),

            Tool::make('list_payouts', 'Payouts to landlords (newest first), landlords holding money, and government fees payable.')
                ->covers('PayoutController@index')
                ->args(['landlord_id' => S::int(), 'limit' => S::int('Up to 500, default 100')])
                ->handle(function (array $a) {
                    $statements = app(StatementService::class);

                    return Result::ok([
                        'payouts' => Payout::with('landlord:id,code,legal_name')->when($a['landlord_id'] ?? null, fn ($q, $id) => $q->where('landlord_id', $id))
                            ->orderByDesc('id')->limit(min(500, (int) ($a['limit'] ?? 100)))->get(),
                        'landlords_holding_money' => Landlord::orderBy('code')->get()->map(fn (Landlord $l) => ['landlord_id' => $l->id, 'code' => $l->code] + $statements->position($l))
                            ->filter(fn ($row) => (float) $row['held'] !== 0.0)->values(),
                        'govt_fees_payable' => Money::decimal(-app(LedgerReports::class)->balance('gala', '2100')),
                    ], 'Payouts.');
                }),

            Tool::make('record_payout', 'Record a payout to a landlord from client money, with the bank proof (upload_id). Paying more than the available balance needs override_reason and the Owner role.')
                ->scope('write:finance')->can('record-payouts')->confirm()->covers('PayoutController@store')
                ->args(['landlord_id!' => S::int(), 'amount!' => S::money(), 'paid_on!' => S::date(), 'bank_reference!' => S::string('', 100),
                    'upload_id' => S::string('Proof of the transfer'), 'override_reason' => S::string('', 255)])
                ->handle(function (array $a) {
                    $landlord = Landlord::findOrFail($a['landlord_id']);
                    $proof = isset($a['upload_id']) ? app(Uploads::class)->find($a['upload_id'])->asUploadedFile() : null;
                    $payout = app(PayoutService::class)->record($landlord, array_intersect_key($a, array_flip(['amount', 'paid_on', 'bank_reference', 'override_reason'])), $proof);

                    return Result::ok($payout, "{$payout->ref}: ".Money::format($payout->amount)." to {$landlord->code} recorded.");
                }),

            Tool::make('reverse_payout', 'Reverse a recorded payout; the money goes back into the landlord\'s balance.')
                ->scope('write:finance')->can('record-payouts')->confirm()->covers('PayoutController@reverse')
                ->args(['payout_id!' => S::int(), 'reason!' => S::string('', 255)])
                ->handle(fn (array $a) => Result::ok(app(PayoutService::class)->reverse(Payout::findOrFail($a['payout_id']), $a['reason']), 'Payout reversed.')),

            Tool::make('record_channel_payout', 'A channel\'s payout for one reservation arrived in the client money account (S4). The bank module\'s matching does this from a statement; this is the manual way.')
                ->scope('write:finance')->can('record-payouts')->confirm()->covers('PayoutController@channelReceipt')
                ->args(['reservation_id!' => S::int(), 'amount!' => S::money(), 'date!' => S::date(), 'bank_reference!' => S::string('', 100)])
                ->handle(function (array $a) {
                    self::notFuture($a['date']);
                    $entry = app(MoneyMovements::class)->channelPayoutReceived(Reservation::findOrFail($a['reservation_id']), Money::fils($a['amount']), $a['date'], $a['bank_reference']);

                    return Result::ok($entry, "Channel payout recorded as {$entry->ref}.");
                }),

            Tool::make('remit_govt_fees', 'Tourism Dirham and other government fees paid over to the authority (S6).')
                ->scope('write:finance')->can('record-payouts')->confirm()->covers('PayoutController@remitGovtFees')
                ->args(['amount!' => S::money(), 'date!' => S::date(), 'bank_reference!' => S::string('', 100)])
                ->handle(function (array $a) {
                    self::notFuture($a['date']);
                    $entry = app(MoneyMovements::class)->govtFeesRemitted(Money::fils($a['amount']), $a['date'], $a['bank_reference']);

                    return Result::ok($entry, "Government fee payment recorded as {$entry->ref}.");
                }),
        ];
    }

    private static function notFuture(string $date): void
    {
        if ($date > Dubai::today()->toDateString()) {
            throw new ToolError('The date cannot be in the future.');
        }
    }
}
