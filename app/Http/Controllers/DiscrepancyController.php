<?php

namespace App\Http\Controllers;

use App\Enums\DiscrepancyStatus;
use App\Models\Discrepancy;
use App\Services\DiscrepancyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DiscrepancyController extends Controller
{
    public function index(Request $request): View
    {
        $status = $request->query('status', 'active');
        $type = $request->query('type');

        return view('discrepancies.index', [
            'discrepancies' => Discrepancy::with(['reservation.listing.property', 'owner', 'resolvedBy'])
                ->when($status === 'active', fn ($q) => $q->active())
                ->when(in_array($status, ['resolved', 'accepted', 'open', 'investigating'], true), fn ($q) => $q->where('status', $status))
                ->when($type, fn ($q) => $q->where('type', $type))
                ->orderByDesc('id')->paginate(50)->withQueryString(),
            'status' => $status,
            'type' => $type,
            'statuses' => DiscrepancyStatus::cases(),
            'activeCount' => Discrepancy::active()->count(),
        ]);
    }

    public function update(Request $request, Discrepancy $discrepancy, DiscrepancyService $service): RedirectResponse
    {
        $service->update($discrepancy, $request->only(['status', 'resolution_note']), $request->user());

        return back()->with('status', "Discrepancy {$discrepancy->id} is now {$discrepancy->status->value}.");
    }
}
