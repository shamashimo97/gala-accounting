<?php

namespace App\Services;

use App\Models\Company;
use App\Services\EInvoicing\PintAe;
use Illuminate\Support\Facades\Validator;

/** Gala Guests' own company profile (shown on every fee invoice). Used by the screen and the MCP. */
class CompanyProfile
{
    public function update(array $input): Company
    {
        $input['bank_iban'] = filled($input['bank_iban'] ?? null) ? strtoupper(preg_replace('/\s+/', '', (string) $input['bank_iban'])) : null;
        $input['bank_swift'] = filled($input['bank_swift'] ?? null) ? strtoupper(trim((string) $input['bank_swift'])) : null;

        $data = Validator::make($input, [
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
            'trade_licence_authority' => ['nullable', 'string', 'max:255'],
            'address_street' => ['nullable', 'string', 'max:255'],
            'address_city' => ['nullable', 'string', 'max:100'],
            'emirate' => ['nullable', 'in:'.implode(',', array_keys(PintAe::EMIRATES))],
        ], ['trn.digits' => 'A TRN has exactly 15 digits.'])->validate();

        $company = Company::current();
        $company->update($data);

        return $company;
    }
}
