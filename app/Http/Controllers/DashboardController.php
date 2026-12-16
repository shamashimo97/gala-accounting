<?php

namespace App\Http\Controllers;

use App\Enums\DocumentType;
use App\Models\AuditLog;
use App\Models\Discrepancy;
use App\Models\Document;
use App\Models\FeeAgreement;
use App\Models\HostawayListing;
use App\Models\Landlord;
use App\Models\PeriodLock;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\SyncRun;
use App\Services\AccountantQuestions;
use App\Services\Bank\BankCycles;
use App\Services\MasterData\MasterDataCompleteness;
use App\Services\Vat\VatMonitor;
use App\Support\Dubai;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, MasterDataCompleteness $completeness, VatMonitor $vat, BankCycles $cycles, AccountantQuestions $questions): View
    {
        $bankDue = $cycles->due();

        return view('dashboard', [
            'vatReminders' => $vat->reminders(),
            'vatThresholdAlerts' => $vat->thresholdAlerts(),
            'bankDue' => $bankDue,
            'landlords' => Landlord::count(),
            'properties' => Property::count(),
            'unmappedListings' => HostawayListing::unmapped()->count(),
            'blockedProperties' => $completeness->report()->where('blocking', '>', 0)->count(),
            'openDiscrepancies' => Discrepancy::active()->count(),
            'reservations' => Reservation::count(),
            'dueProFormas' => Document::currentProForma()->where('type', DocumentType::ProFormaGuest)->whereDate('conversion_due_date', '<=', Dubai::today()->toDateString())->count(),
            'taxInvoices' => Document::tax()->count(),
            'lastSync' => SyncRun::where('status', 'completed')->where('scope', 'window')->latest('id')->first(),
            'unconfirmedAgreements' => FeeAgreement::whereNull('confirmed_at')->count(),
            'activeLocks' => PeriodLock::active()->count(),
            'latestLock' => PeriodLock::active()->where('entity_type', PeriodLock::ENTITY_GALA)->max('period'),
            'accountantQuestionsOpen' => $questions->openCount(),
            'recentActivity' => $request->user()->can('view-audit-log')
                ? AuditLog::with('user')->latest('id')->limit(8)->get()
                : collect(),
        ]);
    }
}
