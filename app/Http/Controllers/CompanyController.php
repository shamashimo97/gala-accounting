<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\CompanyProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CompanyController extends Controller
{
    public function edit(): View
    {
        return view('company.edit', ['company' => Company::current()]);
    }

    public function update(Request $request, CompanyProfile $profile): RedirectResponse
    {
        $profile->update($request->only(['legal_name', 'trade_licence_no', 'trn', 'address', 'email', 'phone', 'bank_name', 'bank_account_name', 'bank_iban', 'bank_swift', 'invoice_footer']));

        return back()->with('status', 'Company profile saved.');
    }
}
