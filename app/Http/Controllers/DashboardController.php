<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Discrepancy;
use App\Models\FeeAgreement;
use App\Models\HostawayListing;
use App\Models\Landlord;
use App\Models\PeriodLock;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\SyncRun;
use App\Services\MasterData\MasterDataCompleteness;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, MasterDataCompleteness $completeness): View
    {
        return view('dashboard', [
            'landlords' => Landlord::count(),
            'properties' => Property::count(),
            'unmappedListings' => HostawayListing::unmapped()->count(),
            'blockedProperties' => $completeness->report()->where('blocking', '>', 0)->count(),
            'openDiscrepancies' => Discrepancy::active()->count(),
            'reservations' => Reservation::count(),
            'lastSync' => SyncRun::where('status', 'completed')->where('scope', 'window')->latest('id')->first(),
            'unconfirmedAgreements' => FeeAgreement::whereNull('confirmed_at')->count(),
            'activeLocks' => PeriodLock::active()->count(),
            'latestLock' => PeriodLock::active()->where('entity_type', PeriodLock::ENTITY_GALA)->max('period'),
            'recentActivity' => $request->user()->can('view-audit-log')
                ? AuditLog::with('user')->latest('id')->limit(8)->get()
                : collect(),
        ]);
    }
}
