<?php

namespace App\Http\Controllers;

use App\Enums\BreakdownCode;
use App\Exceptions\HostawayException;
use App\Models\FinanceFieldMapping;
use App\Models\Reservation;
use App\Models\ReservationLine;
use App\Models\SyncRun;
use App\Services\Hostaway\HostawayClient;
use App\Services\Hostaway\HostawaySync;
use App\Services\Hostaway\ReservationImporter;
use App\Support\Dubai;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SyncController extends Controller
{
    public function index(HostawayClient $client): View
    {
        return view('sync.index', [
            'configured' => $client->isConfigured(),
            'webhookConfigured' => filled(config('hostaway.webhook_user')) && filled(config('hostaway.webhook_password')),
            'runs' => SyncRun::with('startedBy')->latest('id')->limit(30)->get(),
            'mappings' => FinanceFieldMapping::orderBy('hostaway_name')->get(),
            'unclassified' => ReservationLine::where('code', BreakdownCode::Unclassified)
                ->selectRaw('lower(source_name) as name, max(channel_label) as label, max(source_type) as type, count(*) as uses')
                ->groupByRaw('lower(source_name)')->orderByDesc('uses')->get(),
            'codes' => BreakdownCode::mappable(),
            'defaultFrom' => Dubai::today()->subDays((int) config('hostaway.sync_days_back'))->toDateString(),
            'defaultTo' => Dubai::today()->addDays((int) config('hostaway.sync_days_forward'))->toDateString(),
        ]);
    }

    public function store(Request $request, HostawaySync $sync, HostawayClient $client): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:test,listings,window'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        // A long window can take minutes; the 02:00 run and the command line have no such limit.
        set_time_limit(600);

        try {
            if ($data['action'] === 'test') {
                return back()->with('status', 'Connected. Hostaway reports '.$client->testConnection()['listings'].' listing(s).');
            }

            $run = $data['action'] === 'listings'
                ? $sync->listingsOnly('ui', $request->user()->id)
                : $sync->window($data['from'] ?? null, $data['to'] ?? null, 'ui', $request->user()->id);
        } catch (HostawayException $e) {
            return back()->withErrors(['sync' => $e->getMessage()]);
        }

        $c = $run->counts;

        return back()->with('status', "Sync run {$run->id}: {$c['listings']} listing(s), {$c['fetched']} reservation(s) fetched, {$c['created']} new, {$c['updated']} changed, {$c['unchanged']} unchanged.");
    }

    /** Classify a Hostaway finance field, then re-derive every reservation that uses it. */
    public function storeMapping(Request $request, ReservationImporter $importer): RedirectResponse
    {
        $request->merge(['hostaway_name' => FinanceFieldMapping::normalise($request->input('hostaway_name'))]);

        $data = $request->validate([
            'hostaway_name' => ['required', 'string', 'max:255'],
            'code' => ['required', Rule::in(array_map(fn ($c) => $c->value, BreakdownCode::mappable()))],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        FinanceFieldMapping::updateOrCreate(['hostaway_name' => $data['hostaway_name']], ['code' => $data['code'], 'note' => $data['note'] ?? null]);

        $affected = Reservation::whereHas('lines', fn ($q) => $q->whereRaw('lower(source_name) = ?', [$data['hostaway_name']]))->get();
        $affected->each(fn (Reservation $r) => $importer->rederive($r));

        return back()->with('status', "Mapping saved. {$affected->count()} reservation(s) re-derived.");
    }
}
