<?php

namespace App\Services\Bank;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\User;
use App\Services\Ledger\JournalPairService as J;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Gala Guests' bank accounts: each has its own ledger account, and an opening balance posted once. */
class BankAccounts
{
    public function __construct(private J $journals, private BankCycles $cycles) {}

    public function create(array $input, User $by): BankAccount
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:100', 'unique:bank_accounts,name'],
            'bank' => ['nullable', 'string', 'max:100'],
            'iban' => ['nullable', 'string', 'max:40'],
            'currency' => ['required', 'string', 'size:3'],
            'type' => ['required', Rule::in(array_keys(BankAccount::TYPES))],
            'opening_balance' => ['nullable', 'numeric'],
            'opening_rate' => ['nullable', 'numeric', 'gt:0'],
            'opening_date' => ['required', 'date_format:Y-m-d'],
            'bank_parser_profile_id' => ['nullable', 'exists:bank_parser_profiles,id'],
        ])->validate();

        $currency = strtoupper($data['currency']);
        if ($currency !== 'AED' && empty($data['opening_rate']) && Money::fils($data['opening_balance'] ?? 0) !== 0) {
            throw ValidationException::withMessages(['opening_rate' => "Give the AED rate for 1 {$currency} at the opening date."]);
        }

        return DB::transaction(function () use ($data, $currency, $by) {
            $gl = $this->ledgerAccountFor($data['type'], $data['name']);
            $opening = Money::fils($data['opening_balance'] ?? 0);

            $account = BankAccount::create([
                'name' => $data['name'], 'bank' => $data['bank'] ?? '',
                'iban' => filled($data['iban'] ?? null) ? strtoupper(preg_replace('/\s+/', '', $data['iban'])) : null,
                'currency' => $currency, 'type' => $data['type'],
                'opening_balance' => Money::decimal($opening),
                'opening_rate' => $currency === 'AED' ? null : ($data['opening_rate'] ?? null),
                'opening_date' => $data['opening_date'], 'account_id' => $gl->id,
                'bank_parser_profile_id' => $data['bank_parser_profile_id'] ?? null, 'active' => true, 'created_by' => $by->id,
            ]);

            // The balance the account started with, so the ledger account and the bank agree from day one.
            $aed = $currency === 'AED' ? $opening : (int) round($opening * (float) ($data['opening_rate'] ?? 0));
            if ($aed !== 0) {
                $entry = $this->journals->postGala($data['opening_date'], 'OPEN', "Opening balance – {$account->name}", [
                    J::dr($gl->code, $aed), J::cr('3900', $aed),
                ], ['source_type' => $account->getMorphClass(), 'source_id' => $account->id, 'amount' => abs($aed)]);
                $account->update(['opening_entry_id' => $entry->id]);
            }

            $this->cycles->ensure($account);
            AuditLog::record('bank_account.created', $account, [], ['name' => $account->name, 'type' => $account->type, 'ledger_account' => $gl->code, 'opening_balance' => Money::decimal($opening)]);

            return $account;
        });
    }

    /** Details only. The currency, type, ledger account and opening balance are fixed once the account exists. */
    public function update(BankAccount $account, array $input): BankAccount
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:100', Rule::unique('bank_accounts', 'name')->ignore($account->id)],
            'bank' => ['nullable', 'string', 'max:100'],
            'iban' => ['nullable', 'string', 'max:40'],
            'bank_parser_profile_id' => ['nullable', 'exists:bank_parser_profiles,id'],
            'active' => ['nullable', 'boolean'],
        ])->validate();

        $account->update([
            'name' => $data['name'], 'bank' => $data['bank'] ?? '',
            'iban' => filled($data['iban'] ?? null) ? strtoupper(preg_replace('/\s+/', '', $data['iban'])) : $account->iban,
            'bank_parser_profile_id' => $data['bank_parser_profile_id'] ?? null,
            'active' => (bool) ($data['active'] ?? $account->active),
        ]);

        return $account;
    }

    /**
     * The first client money account uses 1000 and the first operating account 1010, the accounts every
     * other part of the system already posts to. Any further bank account gets its own code from 1020.
     */
    private function ledgerAccountFor(string $type, string $name): Account
    {
        $taken = BankAccount::pluck('account_id')->all();
        $preferred = match ($type) {
            BankAccount::CLIENT_MONEY, BankAccount::COMBINED => Account::BANK_CLIENT,
            BankAccount::OPERATING => Account::BANK_OPERATING,
            default => null,
        };

        if ($preferred !== null) {
            $account = Account::of(Account::GALA, $preferred);
            if (! in_array($account->id, $taken, true)) {
                return $account;
            }
        }

        for ($code = 1020; $code < 1100; $code += 10) {
            if (! Account::where('book', Account::GALA)->where('code', (string) $code)->exists()) {
                return Account::create(['book' => Account::GALA, 'code' => (string) $code, 'name' => mb_substr(in_array($type, [BankAccount::CASH, BankAccount::CRYPTO], true) ? $name : "Bank – {$name}", 0, 100), 'type' => 'asset', 'dimension' => null, 'system' => true]);
            }
        }

        throw ValidationException::withMessages(['name' => 'No free ledger account code is left for another bank account.']);
    }
}
