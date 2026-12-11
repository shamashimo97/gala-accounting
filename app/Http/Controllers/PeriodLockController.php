<?php

namespace App\Http\Controllers;

use App\Models\PeriodLock;
use App\Services\PeriodLocks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PeriodLockController extends Controller
{
    public function index(): View
    {
        return view('period-locks.index', [
            'locks' => PeriodLock::with(['lockedBy', 'unlockedBy'])->orderByDesc('period')->orderByDesc('id')->paginate(50),
        ]);
    }

    /** Phase 1 locks Gala Guests' own ledger month; landlord-month locks arrive with statements (phase 6). */
    public function store(Request $request, PeriodLocks $locks): RedirectResponse
    {
        $data = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $locks->lock($data['period'], $request->user(), $data['reason'] ?? null);

        return back()->with('status', "Period {$data['period']} locked.");
    }

    public function unlock(Request $request, PeriodLock $periodLock, PeriodLocks $locks): RedirectResponse
    {
        $data = $request->validate(['unlock_reason' => ['required', 'string', 'min:10', 'max:1000']]);

        $locks->unlock($periodLock, $request->user(), $data['unlock_reason']);

        return back()->with('status', "Period {$periodLock->period} unlocked.");
    }
}
