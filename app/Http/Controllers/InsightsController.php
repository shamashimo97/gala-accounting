<?php

namespace App\Http\Controllers;

use App\Services\Ledger\CompanyInsights;
use App\Services\Ledger\FinancialStatements;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Company insights: the owner's financial dashboard (super admin only). */
class InsightsController extends Controller
{
    public function index(Request $request, FinancialStatements $fs, CompanyInsights $insights): View
    {
        $preset = $request->filled('from') || $request->filled('to') ? 'custom' : $request->query('preset', 'ytd');
        $compare = in_array($request->query('compare'), ['previous', 'last_year'], true) ? $request->query('compare') : 'last_year';
        $period = $fs->period($preset, $request->query('from'), $request->query('to'), $compare);

        return view('insights.index', ['i' => $insights->build($period), 'filters' => $request->only(['preset', 'from', 'to', 'compare'])]);
    }
}
