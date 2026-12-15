<?php

namespace App\Http\Controllers;

use App\Models\BackfillRun;
use App\Services\Backfill\Backfill;
use App\Support\Dubai;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** System → Backfill (Owner): readiness, dry run, commit, and every run's report. */
class BackfillController extends Controller
{
    public function index(Request $request, Backfill $backfill): View
    {
        $range = $this->range($request);

        return view('backfill.index', [
            'from' => $range['from'], 'to' => $range['to'],
            'readiness' => $backfill->readiness($range['from'], $range['to']),
            'runs' => BackfillRun::with('startedBy')->latest('id')->limit(20)->get(),
            'latest' => BackfillRun::latest('id')->first(),
        ]);
    }

    public function show(BackfillRun $run): View
    {
        return view('backfill.show', ['run' => $run]);
    }

    public function dryRun(Request $request, Backfill $backfill): RedirectResponse
    {
        @set_time_limit(0);
        $range = $this->range($request);
        $run = $backfill->dryRun($range['from'], $range['to'], $request->user());

        return redirect()->route('backfill.show', $run)->with('status', $run->passed() ? 'Dry run passed. Nothing was kept.' : 'Dry run did not pass. See the report.');
    }

    public function commit(Request $request, Backfill $backfill): RedirectResponse
    {
        @set_time_limit(0);
        $range = $this->range($request);
        $run = $backfill->commit($range['from'], $range['to'], $request->user());

        return redirect()->route('backfill.show', $run)->with('status', $run->passed() ? 'Backfill committed.' : 'Backfill stopped. See the report.');
    }

    /** @return array{from: string, to: string} */
    private function range(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.Backfill::START],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.Dubai::today()->toDateString()],
        ]);

        return ['from' => $data['from'] ?? Backfill::START, 'to' => $data['to'] ?? Dubai::today()->toDateString()];
    }
}
