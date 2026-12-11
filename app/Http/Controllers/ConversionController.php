<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use App\Models\Landlord;
use App\Models\Property;
use App\Services\Documents\ConversionCalendar;
use App\Services\Documents\ConversionService;
use App\Support\Dubai;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ConversionController extends Controller
{
    public function index(Request $request, ConversionCalendar $calendar): View
    {
        [$view, $anchor, $from, $to] = $this->range($request);
        $filters = $request->only(['landlord_id', 'property_id', 'channel_id']);
        $entries = $calendar->entries($from, $to, $filters);

        return view('conversions.index', [
            'view' => $view,
            'anchor' => $anchor,
            'from' => $from,
            'to' => $to,
            'today' => Dubai::today()->toDateString(),
            'entries' => $entries,
            'byDay' => $entries->groupBy('date'),
            // Blocked conversions from before this view must not drop out of sight.
            'earlierBlocked' => $calendar->entries($from->subDays(180), $from->subDay(), $filters)->where('kind', 'blocked')->values(),
            'filters' => $filters,
            'landlords' => Landlord::orderBy('code')->get(['id', 'code', 'legal_name']),
            'properties' => Property::orderBy('official_name')->get(['id', 'official_name']),
            'channels' => Channel::orderBy('sort')->get(['id', 'name']),
            'previous' => ($view === 'week' ? $anchor->subWeek() : $anchor->subMonthNoOverflow())->toDateString(),
            'next' => ($view === 'week' ? $anchor->addWeek() : $anchor->addMonthNoOverflow())->toDateString(),
        ]);
    }

    public function export(Request $request, ConversionCalendar $calendar): StreamedResponse
    {
        [, , $from, $to] = $this->range($request, grid: false);
        $entries = $calendar->entries($from, $to, $request->only(['landlord_id', 'property_id', 'channel_id']));

        return response()->streamDownload(function () use ($entries) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date', 'Status', 'Hostaway reservation ID', 'Check-in', 'Property', 'Landlord code', 'Channel', 'Serials', 'Total guest paid', 'Notes']);

            foreach ($entries as $e) {
                fputcsv($out, [
                    $e['date'], $e['kind'], $e['reservation']->hostaway_reservation_id, $e['reservation']->check_in->format('Y-m-d'),
                    $e['property'], $e['landlord'], $e['channel'], implode(' / ', $e['serials']), $e['gross'], implode('; ', $e['reasons']),
                ]);
            }

            fclose($out);
        }, "conversions-{$from->toDateString()}-to-{$to->toDateString()}.csv", ['Content-Type' => 'text/csv']);
    }

    /** Convert everything that is due, now, instead of waiting for the 03:00 job. */
    public function run(ConversionService $conversion): RedirectResponse
    {
        try {
            $report = $conversion->run(source: 'ui');
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['conversion' => 'The conversion run stopped: '.$e->getMessage()]);
        }

        return back()->with('status', count($report['converted']).' converted, '.count($report['blocked']).' blocked.');
    }

    /** @return array{0: string, 1: CarbonImmutable, 2: CarbonImmutable, 3: CarbonImmutable} */
    private function range(Request $request, bool $grid = true): array
    {
        $view = $request->query('view') === 'week' ? 'week' : 'month';
        $date = $request->query('date');
        $anchor = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? CarbonImmutable::parse($date, config('gala.timezone')) : Dubai::today();

        if ($view === 'week') {
            return [$view, $anchor, $anchor->startOfWeek(), $anchor->endOfWeek()];
        }

        // The month grid shows whole weeks, Monday to Sunday.
        return $grid
            ? [$view, $anchor, $anchor->startOfMonth()->startOfWeek(), $anchor->endOfMonth()->endOfWeek()]
            : [$view, $anchor, $anchor->startOfMonth(), $anchor->endOfMonth()];
    }
}
