<?php

namespace App\Services\Expenses;

use App\Models\Supplier;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Single entry point for creating and changing suppliers (UI and, later, MCP). */
class SupplierService
{
    /** @param  array<string, mixed>  $input */
    public function save(array $input, ?Supplier $supplier = null): Supplier
    {
        foreach (['country', 'trn'] as $key) {
            if (isset($input[$key]) && is_string($input[$key])) {
                $input[$key] = strtoupper(preg_replace('/\s+/', '', $input[$key]));
            }
        }

        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'country' => ['required', 'regex:/^[A-Z]{2}$/'],
            'emirate' => ['nullable', 'required_if:country,AE', Rule::in(Supplier::EMIRATES)],
            'trn' => ['nullable', 'digits:15'],
            'address' => ['nullable', 'string', 'max:500'],
            'email' => ['nullable', 'email', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'active' => ['nullable', 'boolean'],
        ], [
            'trn.digits' => 'A UAE TRN has exactly 15 digits.',
            'country.regex' => 'Use the two-letter country code, for example AE, IE or US.',
            'emirate.required_if' => 'Choose the emirate for a UAE supplier.',
        ])->validate();

        if ($data['country'] !== 'AE') {
            $data['emirate'] = null;
        }
        $data['active'] = (bool) ($data['active'] ?? true);
        $data['trn'] = filled($data['trn'] ?? null) ? $data['trn'] : null;

        if ($supplier) {
            $supplier->update($data);

            return $supplier;
        }

        return Supplier::create($data);
    }
}
