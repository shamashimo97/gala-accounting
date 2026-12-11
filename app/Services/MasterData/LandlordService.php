<?php

namespace App\Services\MasterData;

use App\Enums\LandlordStatus;
use App\Enums\LandlordType;
use App\Models\Landlord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Single entry point for creating and changing landlords (UI, CSV import and, later, MCP). */
class LandlordService
{
    /** @return array<string, mixed> */
    public function rules(?Landlord $landlord = null): array
    {
        return [
            'code' => ['nullable', 'regex:/^LL\d{4}$/', Rule::unique('landlords', 'code')->ignore($landlord)],
            'legal_name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(LandlordType::class)],
            'id_document_type' => ['nullable', Rule::in(['emirates_id', 'passport', 'trade_licence'])],
            'id_document_ref' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'vat_registered' => ['nullable', 'boolean'],
            'trn' => ['nullable', 'required_if_accepted:vat_registered', 'digits:15'],
            'vat_period_type' => ['nullable', Rule::in(['quarterly', 'monthly'])],
            'vat_stagger' => ['nullable', Rule::in(['jan_mar', 'feb_apr', 'mar_may'])],
            'gala_files_return' => ['nullable', 'boolean'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_account_name' => ['nullable', 'string', 'max:255'],
            'bank_iban' => ['nullable', 'string', 'regex:/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/'],
            'bank_swift' => ['nullable', 'string', 'regex:/^[A-Z0-9]{8}([A-Z0-9]{3})?$/'],
            'status' => ['nullable', Rule::enum(LandlordStatus::class)],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * Create or update a landlord. Only keys present in $input are changed on update.
     *
     * @param  array<string, mixed>  $input
     */
    public function save(array $input, ?Landlord $landlord = null): Landlord
    {
        foreach (['bank_iban', 'bank_swift'] as $key) {
            if (isset($input[$key]) && is_string($input[$key])) {
                $input[$key] = strtoupper(preg_replace('/\s+/', '', $input[$key]));
            }
        }

        // On update, validate the merged record so partial input (CSV import) still checks cross-field rules.
        $merged = $landlord ? array_merge($landlord->only(array_keys($this->rules())), $input) : $input;
        $merged['type'] = $merged['type'] instanceof LandlordType ? $merged['type']->value : ($merged['type'] ?? null);
        $merged['status'] = ($merged['status'] ?? null) instanceof LandlordStatus ? $merged['status']->value : ($merged['status'] ?? null);

        $data = Validator::make($merged, $this->rules($landlord), [
            'trn.required_if_accepted' => 'A TRN is required for a VAT-registered landlord.',
            'trn.digits' => 'A TRN has exactly 15 digits.',
            'code.regex' => 'A landlord code looks like LL0007.',
        ])->validate();

        // A TRN and VAT period only make sense for a registered landlord.
        if (($data['vat_registered'] ?? null) !== null) {
            $data['vat_registered'] = (bool) $data['vat_registered'];
        }
        if (($data['vat_registered'] ?? null) !== true) {
            $data['trn'] = $data['vat_period_type'] = $data['vat_stagger'] = null;
            $data['gala_files_return'] = false;
        }
        $data['gala_files_return'] = (bool) ($data['gala_files_return'] ?? false);

        return DB::transaction(function () use ($data, $landlord) {
            if ($landlord) {
                unset($data['code']); // immutable
                $data['status'] ??= $landlord->status->value;
                $landlord->update($data);

                return $landlord;
            }

            $data['code'] = $data['code'] ?? $this->nextCode();
            $data['status'] ??= LandlordStatus::Active->value;

            return Landlord::create($data);
        });
    }

    /** Next free code in creation order: LL0001, LL0002, ... */
    public function nextCode(): string
    {
        $last = Landlord::query()->lockForUpdate()->max('code');

        return sprintf('LL%04d', $last ? ((int) substr($last, 2)) + 1 : 1);
    }
}
