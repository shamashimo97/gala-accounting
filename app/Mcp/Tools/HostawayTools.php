<?php

namespace App\Mcp\Tools;

use App\Enums\BreakdownCode;
use App\Exceptions\HostawayException;
use App\Mcp\Call;
use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\AuditLog;
use App\Models\BankLineMatch;
use App\Models\Discrepancy;
use App\Models\Document;
use App\Models\ExpectedMovement;
use App\Models\FinanceFieldMapping;
use App\Models\JournalEntry;
use App\Models\Reservation;
use App\Models\ReservationLine;
use App\Models\ReservationSnapshot;
use App\Models\SyncRun;
use App\Services\DiscrepancyService;
use App\Services\Documents\InvoiceReadiness;
use App\Services\Hostaway\HostawayClient;
use App\Services\Hostaway\HostawaySync;
use App\Services\Hostaway\ReservationImporter;

/** Hostaway sync, reservations and discrepancies. */
final class HostawayTools
{
    /** @return list<Tool> */
    public static function tools(): array
    {
        return [
            Tool::make('hostaway_test_connection', 'Check the Hostaway credentials and count the listings Hostaway reports.')
                ->scope('write:masterdata')->can('run-sync')->ownTransactions()
                ->handle(function () {
                    $client = app(HostawayClient::class);
                    if (! $client->isConfigured()) {
                        throw new ToolError('Hostaway credentials are not set in .env.');
                    }

                    return Result::ok($client->testConnection(), 'Connected to Hostaway.');
                }),

            Tool::make('sync_hostaway', 'Pull from Hostaway: listings only, a check-in date window (default: the usual window), or one reservation. Changes create snapshots; pro formas follow.')
                ->scope('write:masterdata')->can('run-sync')->ownTransactions()->covers('SyncController@store', 'ReservationController@sync')
                ->args(['scope!' => S::enum(['listings', 'date_range', 'reservation']), 'from' => S::date(), 'to' => S::date(), 'hostaway_reservation_id' => S::int()])
                ->handle(function (array $a, Call $call) {
                    $sync = app(HostawaySync::class);
                    set_time_limit(600);
                    try {
                        $run = match ($a['scope']) {
                            'listings' => $sync->listingsOnly('mcp', $call->user->id),
                            'date_range' => $sync->window($a['from'] ?? null, $a['to'] ?? null, 'mcp', $call->user->id),
                            'reservation' => $sync->reservation((int) ($a['hostaway_reservation_id'] ?? throw new ToolError('hostaway_reservation_id is required.')), 'mcp', $call->user->id),
                        };
                    } catch (HostawayException $e) {
                        throw new ToolError($e->getMessage());
                    }

                    return Result::ok($run, "Sync run {$run->id}: ".json_encode($run->counts));
                }),

            Tool::make('hostaway_sync_log', 'Recent sync runs, finance-field mappings, and Hostaway finance fields not yet classified.')
                ->covers('SyncController@index')
                ->handle(fn () => Result::ok([
                    'configured' => app(HostawayClient::class)->isConfigured(),
                    'runs' => SyncRun::latest('id')->limit(30)->get(),
                    'mappings' => FinanceFieldMapping::orderBy('hostaway_name')->get(),
                    'unclassified' => ReservationLine::where('code', BreakdownCode::Unclassified)
                        ->selectRaw('lower(source_name) as name, max(channel_label) as label, count(*) as uses')->groupByRaw('lower(source_name)')->orderByDesc('uses')->get(),
                ], 'Sync log.')),

            Tool::make('map_finance_field', 'Classify a Hostaway finance field (e.g. "Tourism Dirham fee" is tourism_dirham), then re-derive every reservation that uses it. This decides how a charge is invoiced and taxed.')
                ->scope('write:masterdata')->can('resolve-discrepancies')->confirm()->covers('SyncController@storeMapping')
                ->args(['hostaway_name!' => S::string('', 255), 'code!' => S::enum(array_map(fn ($c) => $c->value, BreakdownCode::mappable())), 'note' => S::string('', 255)])
                ->handle(function (array $a) {
                    $name = FinanceFieldMapping::normalise($a['hostaway_name']);
                    FinanceFieldMapping::updateOrCreate(['hostaway_name' => $name], ['code' => $a['code'], 'note' => $a['note'] ?? null]);
                    $affected = Reservation::whereHas('lines', fn ($q) => $q->whereRaw('lower(source_name) = ?', [$name]))->get();
                    $affected->each(fn (Reservation $r) => app(ReservationImporter::class)->rederive($r));

                    return Result::ok(['hostaway_name' => $name, 'code' => $a['code'], 'rederived' => $affected->count()], "Mapping saved. {$affected->count()} reservation(s) re-derived.");
                }),

            Tool::make('rederive_breakdown', 'Re-derive one reservation\'s breakdown from its latest snapshot (after a mapping changed).')
                ->scope('write:masterdata')->can('resolve-discrepancies')
                ->args(['reservation_id!' => S::int()])
                ->handle(function (array $a) {
                    $reservation = Reservation::findOrFail($a['reservation_id']);
                    app(ReservationImporter::class)->rederive($reservation);

                    return Result::ok(ReservationImporter::subtotals($reservation->fresh('lines')), 'Re-derived.');
                }),

            Tool::make('list_reservations', 'Reservations, newest check-in first. Filters: search (guest, confirmation code, Hostaway id), status, channel, breakdown status, mapping, check-in range, landlord, property.')
                ->covers('ReservationController@index')
                ->args(['q' => S::string('', 100), 'status' => S::enum(['confirmed', 'cancelled', 'owner_stay', 'not_booked']), 'channel_id' => S::int(), 'breakdown' => S::string('', 20),
                    'mapping' => S::enum(['mapped', 'unmapped']), 'from' => S::date('Check-in from'), 'to' => S::date('Check-in to'), 'landlord_id' => S::int(), 'property_id' => S::int(),
                    'limit' => S::int('Up to 500, default 100')])
                ->handle(function (array $a) {
                    $rows = Reservation::with(['listing.property:id,official_name,landlord_id', 'channel:id,name'])
                        ->when($a['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('guest_name', 'like', "%{$t}%")->orWhere('channel_confirmation_code', 'like', "%{$t}%")->orWhere('hostaway_reservation_id', $t)))
                        ->when($a['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                        ->when($a['channel_id'] ?? null, fn ($q, $v) => $q->where('channel_id', $v))
                        ->when($a['breakdown'] ?? null, fn ($q, $v) => $q->where('breakdown_status', $v))
                        ->when(($a['mapping'] ?? null) === 'mapped', fn ($q) => $q->whereHas('listing', fn ($l) => $l->whereNotNull('property_id')))
                        ->when(($a['mapping'] ?? null) === 'unmapped', fn ($q) => $q->whereHas('listing', fn ($l) => $l->whereNull('property_id')))
                        ->when($a['property_id'] ?? null, fn ($q, $id) => $q->whereHas('listing', fn ($l) => $l->where('property_id', $id)))
                        ->when($a['landlord_id'] ?? null, fn ($q, $id) => $q->whereHas('listing.property', fn ($p) => $p->where('landlord_id', $id)))
                        ->when($a['from'] ?? null, fn ($q, $v) => $q->whereDate('check_in', '>=', $v))
                        ->when($a['to'] ?? null, fn ($q, $v) => $q->whereDate('check_in', '<=', $v))
                        ->orderByDesc('check_in')->orderByDesc('id')->limit(min(500, (int) ($a['limit'] ?? 100)))->get();

                    return Result::ok($rows, $rows->count().' reservation(s).');
                }),

            Tool::make('get_reservation', 'One reservation: breakdown, subtotals, documents, invoice readiness (and what blocks it), ledger postings, bank matching, discrepancies.')
                ->covers('ReservationController@show')
                ->args(['reservation_id!' => S::int('Our id or the Hostaway reservation id')])
                ->handle(function (array $a) {
                    $r = self::reservation($a['reservation_id'])->load(['listing.property.landlord', 'channel', 'lines', 'discrepancies']);

                    return Result::ok([
                        'reservation' => $r,
                        'subtotals' => ReservationImporter::subtotals($r),
                        'documents' => Document::where('reservation_id', $r->id)->orderBy('id')->get(['id', 'type', 'serial', 'version', 'status', 'issue_date', 'date_of_supply', 'conversion_due_date', 'net', 'vat', 'gross']),
                        'invoice_readiness' => app(InvoiceReadiness::class)->assess($r),
                        'journal' => JournalEntry::where('reservation_id', $r->id)->with('lines.account:id,code,name')->orderBy('id')->get(),
                        'bank' => ExpectedMovement::where('source', 'channel_payout')->where('reservation_id', $r->id)->with('matches')->first(),
                        'bank_variances' => BankLineMatch::whereNull('reversed_at')->where('kind', 'variance')->whereHas('expected', fn ($q) => $q->where('reservation_id', $r->id))->get(),
                    ], "Reservation {$r->hostaway_reservation_id} ({$r->status->value}).");
                }),

            Tool::make('get_reservation_snapshot_history', 'Every Hostaway snapshot of a reservation (hash, when, what changed). With snapshot_id, the raw Hostaway JSON, which includes guest contact details.')
                ->can('view-raw-snapshots')->covers('ReservationController@snapshot')
                ->args(['reservation_id!' => S::int(), 'snapshot_id' => S::int()])
                ->handle(function (array $a) {
                    $r = self::reservation($a['reservation_id']);
                    if (isset($a['snapshot_id'])) {
                        $snapshot = ReservationSnapshot::where('reservation_id', $r->id)->findOrFail($a['snapshot_id']);
                        AuditLog::record('snapshot.viewed', $snapshot);

                        return Result::ok(['sha256' => $snapshot->sha256, 'data' => $snapshot->data()], 'Raw snapshot.');
                    }

                    return Result::ok(ReservationSnapshot::where('reservation_id', $r->id)->orderBy('id')->get()->map(fn ($s) => $s->only(['id', 'sha256', 'sync_run_id', 'created_at'])), 'Snapshots.');
                }),

            Tool::make('list_discrepancies', 'Discrepancies: open and investigating by default. Filter by status, type or check.')
                ->covers('DiscrepancyController@index')
                ->args(['status' => S::enum(['active', 'open', 'investigating', 'resolved', 'accepted']), 'type' => S::string('', 60), 'check' => S::string('', 60), 'limit' => S::int('Up to 500, default 100')])
                ->handle(function (array $a) {
                    $status = $a['status'] ?? 'active';
                    $rows = Discrepancy::with(['reservation:id,hostaway_reservation_id', 'landlord:id,code'])
                        ->when($status === 'active', fn ($q) => $q->active())->when($status !== 'active', fn ($q) => $q->where('status', $status))
                        ->when($a['type'] ?? null, fn ($q, $v) => $q->where('type', $v))->when($a['check'] ?? null, fn ($q, $v) => $q->where('check_code', $v))
                        ->orderByDesc('id')->limit(min(500, (int) ($a['limit'] ?? 100)))->get();

                    return Result::ok($rows, $rows->count().' discrepanc'.($rows->count() === 1 ? 'y' : 'ies').'.');
                }),

            Tool::make('update_discrepancy', 'Move a discrepancy to investigating, resolved or accepted, with a note (required to resolve or accept).')
                ->scope('write:finance')->can('resolve-discrepancies')->covers('DiscrepancyController@update')
                ->args(['discrepancy_id!' => S::int(), 'status!' => S::enum(['open', 'investigating', 'resolved', 'accepted']), 'resolution_note' => S::string('', 2000)])
                ->handle(function (array $a, Call $call) {
                    $d = app(DiscrepancyService::class)->update(Discrepancy::findOrFail($a['discrepancy_id']), ['status' => $a['status'], 'resolution_note' => $a['resolution_note'] ?? null], $call->user);

                    return Result::ok($d, "Discrepancy {$d->id} is now {$d->status->value}.");
                }),
        ];
    }

    public static function reservation(int $id): Reservation
    {
        return Reservation::find($id) ?? Reservation::where('hostaway_reservation_id', $id)->firstOrFail();
    }
}
