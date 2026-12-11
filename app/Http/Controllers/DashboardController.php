<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Invitation;
use App\Models\PeriodLock;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        return view('dashboard', [
            'activeUsers' => User::where('is_active', true)->count(),
            'pendingInvitations' => Invitation::usable()->count(),
            'activeLocks' => PeriodLock::active()->count(),
            'latestLock' => PeriodLock::active()->where('entity_type', PeriodLock::ENTITY_GALA)->max('period'),
            'recentActivity' => $request->user()->can('view-audit-log')
                ? AuditLog::with('user')->latest('id')->limit(8)->get()
                : collect(),
        ]);
    }
}
