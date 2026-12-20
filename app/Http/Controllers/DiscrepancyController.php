<?php

namespace App\Http\Controllers;

use App\Enums\DiscrepancyStatus;
use App\Models\Discrepancy;
use App\Services\DiscrepancyService;
use App\Support\DiscrepancyPlaybook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DiscrepancyController extends Controller
{
    public function index(Request $request): View
    {
        $status = $request->query('status', 'active');
        $type = $request->query('type');
        $check = $request->query('check');

        $discrepancies = Discrepancy::with(['reservation.listing.property', 'landlord', 'owner', 'resolvedBy'])
                ->when($status === 'active', fn ($q) => $q->active())
                ->when(in_array($status, ['resolved', 'accepted', 'open', 'investigating'], true), fn ($q) => $q->where('status', $status))
                ->when($type, fn ($q) => $q->where('type', $type))
                ->when($check, fn ($q) => $q->where('check_code', $check))
                ->orderByDesc('id')->paginate(50)->withQueryString();
        $playbook = app(DiscrepancyPlaybook::class);

        return view('discrepancies.index', [
            'discrepancies' => $discrepancies,
            'plays' => $playbook->plays(),
            'steps' => $playbook->steps($discrepancies->getCollection()),
            'status' => $status,
            'type' => $type,
            'check' => $check,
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
