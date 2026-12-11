<?php

namespace App\Http\Controllers;

use App\Models\Company;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CompanyController extends Controller
{
    public function edit(): View
    {
        return view('company.edit', ['company' => Company::current()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->merge([
            'bank_iban' => $request->filled('bank_iban') ? strtoupper(preg_replace('/\s+/', '', $request->input('bank_iban'))) : null,
            'bank_swift' => $request->filled('bank_swift') ? strtoupper(trim($request->input('bank_swift'))) : null,
        ]);

        $data = $request->validate([
            'legal_name' => ['required', 'string', 'max:255'],
            'trade_licence_no' => ['nullable', 'string', 'max:100'],
            'trn' => ['nullable', 'digits:15'],
            'address' => ['nullable', 'string', 'max:1000'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_account_name' => ['nullable', 'string', 'max:255'],
            'bank_iban' => ['nullable', 'regex:/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/'],
            'bank_swift' => ['nullable', 'regex:/^[A-Z0-9]{8}([A-Z0-9]{3})?$/'],
            'invoice_footer' => ['nullable', 'string', 'max:2000'],
        ], ['trn.digits' => 'A TRN has exactly 15 digits.']);

        Company::current()->update($data);

        return back()->with('status', 'Company profile saved.');
    }
}
