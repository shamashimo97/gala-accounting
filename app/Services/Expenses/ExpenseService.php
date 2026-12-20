<?php

namespace App\Services\Expenses;

use App\Enums\AttachmentType;
use App\Enums\VatTreatment;
use App\Exceptions\PeriodLockedException;
use App\Models\Account;
use App\Models\CompanyExpense;
use App\Models\RecurringExpenseRule;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Ledger\JournalPairService as J;
use App\Services\MasterData\AttachmentService;
use App\Services\PeriodLocks;
use App\Services\Settings;
use App\Services\Vat\InputVatClaims;
use App\Support\Dubai;
use App\Support\Money;
use App\Support\Sequence;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gala Guests' own company expenses (Follow-up 5 §3). There are no landlord or property expenses.
 *
 * A draft can be edited freely. Posting writes the journal and from then on the expense can only be
 * reversed. Postings, per line:
 *
 *   standard, recoverable       Dr expense (net)        Dr Input VAT – Recoverable (VAT)   Cr Suppliers Payable
 *   standard, not recoverable   Dr expense (net + VAT)                                     Cr Suppliers Payable
 *   zero-rated / exempt / OOS   Dr expense (net)                                           Cr Suppliers Payable
 *   reverse charge / imports    Dr expense (net)        Dr Input VAT – Reverse charge      Cr Suppliers Payable (net)
 *                                                       Cr Output VAT – Reverse charge     (self-accounted at the VAT rate)
 *
 * Payment is a second entry: Dr Suppliers Payable, Cr Bank.
 */
class ExpenseService
{
    /** Supplier VAT may differ from the exact rate by this many fils per line (suppliers round differently). */
    private const VAT_TOLERANCE_FILS = 5;

    public function __construct(private J $journals, private PeriodLocks $locks, private Settings $settings, private AttachmentService $attachments, private InputVatClaims $claims) {}

    /** Corporate tax treatment of the expense (register only; no tax is computed from it). */
    public const CT_TREATMENTS = [
        'deductible' => 'Deductible',
        'entertainment_50' => 'Client entertainment (50% deductible)',
        'non_deductible' => 'Not deductible (fines, penalties, personal)',
    ];

    /**
     * Create or update a draft.
     *
     * @param  array<string, mixed>  $input  supplier_id, supplier_invoice_no, invoice_date, currency, fx_rate,
     *                                       cost_centre, notes, lines[]: description, account (code), vat_treatment, net, vat
     */
    public function saveDraft(array $input, ?CompanyExpense $expense = null, ?UploadedFile $file = null): CompanyExpense
    {
        if ($expense && $expense->status !== CompanyExpense::DRAFT) {
            throw ValidationException::withMessages(['status' => 'A posted expense cannot be edited. Reverse it and book it again.']);
        }

        $data = Validator::make($input, [
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')],
            'supplier_invoice_no' => ['nullable', 'string', 'max:100'],
            'invoice_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.Dubai::today()->toDateString()],
            'currency' => ['nullable', 'regex:/^[A-Z]{3}$/'],
            'fx_rate' => ['nullable', 'numeric', 'gt:0', 'max:99999'],
            'cost_centre' => ['nullable', Rule::in(CompanyExpense::COST_CENTRES)],
            'received_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.Dubai::today()->toDateString()],
            'source_url' => ['nullable', 'url', 'max:500'],
            'ct_treatment' => ['nullable', Rule::in(array_keys(self::CT_TREATMENTS))],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1'],
            'recurring_expense_rule_id' => ['nullable', 'integer'],
        ], ['invoice_date.before_or_equal' => 'A supplier invoice cannot be dated in the future.', 'received_on.before_or_equal' => 'The day the invoice was received cannot be in the future.', 'lines.required' => 'Add at least one line.'])->validate();

        if (filled($data['received_on'] ?? null) && filled($data['invoice_date'] ?? null) && $data['received_on'] < $data['invoice_date']) {
            throw ValidationException::withMessages(['received_on' => 'The invoice cannot have been received before its date.']);
        }

        $currency = $data['currency'] ?? 'AED';
        $rate = $currency === 'AED' ? '1' : (string) ($data['fx_rate'] ?? '');

        if ($rate === '') {
            throw ValidationException::withMessages(['fx_rate' => "Give the AED exchange rate for {$currency} on the invoice date."]);
        }

        $supplier = Supplier::findOrFail($data['supplier_id']);
        $lines = $this->lines($data['lines'], $rate);
        $key = $this->invoiceKey($data['supplier_invoice_no'] ?? null);
        $this->assertNotDuplicate($supplier, $key, $expense);

        $net = array_sum(array_column($lines, 'net_fils'));
        $vat = array_sum(array_map(fn ($l) => $l['treatment']->supplierChargesVat() ? $l['vat_fils'] : 0, $lines));

        return DB::transaction(function () use ($data, $expense, $supplier, $lines, $key, $currency, $rate, $net, $vat, $file) {
            $attributes = [
                'supplier_id' => $supplier->id,
                'supplier_invoice_no' => filled($data['supplier_invoice_no'] ?? null) ? trim($data['supplier_invoice_no']) : null,
                'invoice_key' => $key,
                'invoice_date' => $data['invoice_date'] ?? null,
                'currency' => $currency,
                'fx_rate' => $rate,
                'cost_centre' => $data['cost_centre'] ?? null,
                'received_on' => $data['received_on'] ?? null,
                'source_url' => $data['source_url'] ?? null,
                'ct_treatment' => $data['ct_treatment'] ?? 'deductible',
                'notes' => $data['notes'] ?? null,
                'net' => Money::decimal($net),
                'vat' => Money::decimal($vat),
                'gross' => Money::decimal($net + $vat),
            ];

            if ($expense) {
                $expense->update($attributes);
                $expense->lines()->delete();
            } else {
                $expense = CompanyExpense::create($attributes + [
                    'ref' => sprintf('EXP-%06d', Sequence::next('EXP')),
                    'status' => CompanyExpense::DRAFT,
                    'recurring_expense_rule_id' => $data['recurring_expense_rule_id'] ?? null,
                    'created_by' => auth()->id(),
                ]);
            }

            foreach ($lines as $i => $line) {
                $expense->lines()->create([
                    'sort' => $i, 'description' => $line['description'], 'account_id' => $line['account']->id,
                    'vat_treatment' => $line['treatment'], 'tax_code' => $line['treatment']->taxCode(),
                    'net_fcy' => $line['net_fcy'], 'vat_fcy' => $line['vat_fcy'],
                    'net' => Money::decimal($line['net_fils']), 'vat' => Money::decimal($line['vat_fils']), 'vat_rate' => $line['vat_rate'],
                ]);
            }

            if ($file) {
                $this->attachments->store($file, $expense, AttachmentType::SupplierInvoice);
            }

            return $expense->fresh(['lines.account', 'supplier']);
        });
    }

    /** Post a draft to the ledger. */
    public function post(CompanyExpense $expense, bool $invoiceToFollow = false): CompanyExpense
    {
        return DB::transaction(function () use ($expense, $invoiceToFollow) {
            $expense = CompanyExpense::whereKey($expense->id)->lockForUpdate()->firstOrFail()->load(['lines.account', 'supplier']);
            $supplier = $expense->supplier;
            $problems = [];

            if ($expense->status !== CompanyExpense::DRAFT) {
                throw ValidationException::withMessages(['status' => "{$expense->ref} is already {$expense->status}."]);
            }

            // [RULE] The supplier's invoice must be attached before an expense is posted.
            // A recurring bill may be booked when it is paid and its invoice attached later (Owner, 2026-12-16),
            // unless input VAT is being recovered: that still needs the tax invoice.
            $recoversVat = $expense->lines->contains(fn ($l) => $l->vat_treatment === VatTreatment::StandardRecoverable);
            $mayFollow = $invoiceToFollow && $expense->recurring_expense_rule_id !== null && ! $recoversVat;
            if (! $mayFollow && ! $expense->attachments()->current()->exists()) {
                $problems[] = 'Attach the supplier\'s invoice before posting.';
            }
            if (blank($expense->supplier_invoice_no) || $expense->invoice_date === null) {
                $problems[] = 'The supplier invoice number and date are required.';
            }
            if ($expense->lines->isEmpty()) {
                $problems[] = 'Add at least one line.';
            }

            foreach ($expense->lines as $line) {
                // [RULE] Input VAT is only recoverable on a valid tax invoice: supplier TRN present and VAT shown.
                if ($line->vat_treatment === VatTreatment::StandardRecoverable && (! preg_match('/^\d{15}$/', (string) $supplier->trn) || Money::fils($line->vat) === 0)) {
                    $problems[] = "\"{$line->description}\": input VAT cannot be recovered without a valid tax invoice (supplier TRN and VAT shown). Add the supplier's TRN, or mark the line as not recoverable.";
                }
                if ($line->vat_treatment === VatTreatment::ReverseChargeServices && ! $supplier->isForeign()) {
                    $problems[] = "\"{$line->description}\": reverse charge is for services bought from a supplier outside the UAE.";
                }
            }

            if ($problems !== []) {
                throw ValidationException::withMessages(['expense' => array_values(array_unique($problems))]);
            }

            $this->assertNotDuplicate($supplier, $expense->invoice_key, $expense);

            // Posted on the supplier's invoice date; if that month is already locked, on the day it is entered.
            $invoiceDate = $expense->invoice_date->format('Y-m-d');
            $date = $this->locks->isLocked($invoiceDate) ? Dubai::today()->toDateString() : $invoiceDate;

            // Which return the input VAT is claimed in; a later period parks the VAT in 1305 until then.
            [$claimPeriod, $claimBasis] = $this->claims->default($expense, $date);
            $vatAccount = $this->claims->postingAccount($claimPeriod, $date);

            $journal = [];
            foreach ($expense->lines as $line) {
                [$net, $vat, $treatment] = [Money::fils($line->net), Money::fils($line->vat), $line->vat_treatment];
                $tag = ['tax_code' => $line->tax_code, 'description' => $line->description];

                $journal[] = J::dr($line->account->code, $treatment === VatTreatment::StandardNonRecoverable ? $net + $vat : $net, $tag);

                if ($treatment === VatTreatment::StandardRecoverable) {
                    $journal[] = J::dr($vatAccount, $vat, $tag);
                } elseif ($treatment->selfAccounted()) {
                    $journal[] = J::dr('1310', $vat, $tag);
                    $journal[] = J::cr('2210', $vat, ['tax_code' => 'RC-OUT', 'description' => $line->description]);
                }
            }
            $journal[] = J::cr('2400', Money::fils($expense->gross), ['description' => $supplier->name]);

            $entry = $this->journals->postGala($date, 'EXP', "{$expense->ref}: {$supplier->name}, invoice {$expense->supplier_invoice_no}", $journal, [
                'source_type' => 'company_expense', 'source_id' => $expense->id,
                'details' => ['invoice_date' => $invoiceDate, 'supplier_trn' => $supplier->trn],
            ]);

            // [RULE] The purchase register number is issued here, in posting order, and never reused.
            $expense->update([
                'status' => CompanyExpense::POSTED, 'posted_on' => $date, 'journal_entry_id' => $entry->id, 'posted_by' => auth()->id(),
                'register_no' => sprintf('PUR-%06d', Sequence::next('PUR')), 'registered_at' => now(),
                'vat_claim_period' => $claimPeriod, 'vat_claim_basis' => $claimBasis,
            ]);
            $this->claims->afterPosting($expense);

            return $expense;
        });
    }

    /** Record that the supplier was paid from the bank. */
    public function pay(CompanyExpense $expense, string $date, ?string $reference, string $bank = Account::BANK_OPERATING): CompanyExpense
    {
        Validator::make(['date' => $date, 'reference' => $reference], [
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Dubai::today()->toDateString()],
            'reference' => ['required', 'string', 'max:100'],
        ], ['date.before_or_equal' => 'A payment cannot be dated in the future.', 'reference.required' => 'Give the bank reference of the payment.'])->validate();

        return DB::transaction(function () use ($expense, $date, $reference, $bank) {
            $expense = CompanyExpense::whereKey($expense->id)->lockForUpdate()->firstOrFail()->load('supplier');

            if ($expense->status !== CompanyExpense::POSTED || $expense->isPaid()) {
                throw ValidationException::withMessages(['status' => "{$expense->ref} is not an unpaid posted expense."]);
            }

            $entry = $this->guard(fn () => $this->journals->postGala($date, 'PAY', "Paid {$expense->supplier->name}, {$expense->ref}", [
                J::dr('2400', Money::fils($expense->gross)),
                J::cr($bank, Money::fils($expense->gross)),
            ], ['source_type' => 'company_expense', 'source_id' => $expense->id, 'details' => ['bank_reference' => $reference]]));

            $expense->update(['paid_on' => $date, 'payment_reference' => $reference, 'payment_entry_id' => $entry->id]);

            return $expense;
        });
    }

    /** Reverse a posted expense (and its payment, if any), dated today. The record stays. */
    public function reverse(CompanyExpense $expense, ?string $reason): CompanyExpense
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Say why this expense is being reversed.']);
        }

        return DB::transaction(function () use ($expense, $reason) {
            $expense = CompanyExpense::whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if ($expense->status !== CompanyExpense::POSTED) {
                throw ValidationException::withMessages(['status' => 'Only a posted expense can be reversed.']);
            }

            $today = Dubai::today()->toDateString();
            $context = ['source_type' => 'company_expense', 'source_id' => $expense->id, 'details' => ['reason' => $reason]];

            $this->guard(function () use ($expense, $today, $context) {
                if ($expense->paymentEntry) {
                    $this->journals->reverse($expense->paymentEntry, $today, 'PAY', "{$expense->ref} reversed: payment reversed", $context);
                }
                $this->journals->reverse($expense->journalEntry, $today, 'EXP', "{$expense->ref} reversed", $context);
                $this->claims->reverseMoves($expense, $today);
            });

            $expense->update(['status' => CompanyExpense::REVERSED, 'reversal_reason' => mb_substr($reason, 0, 255)]);

            return $expense;
        });
    }

    /** Discard a draft that was never posted. A posted expense is reversed instead. */
    public function discardDraft(CompanyExpense $expense): void
    {
        if ($expense->status !== CompanyExpense::DRAFT) {
            throw ValidationException::withMessages(['status' => 'Only a draft can be discarded. Reverse a posted expense instead.']);
        }

        $expense->delete();
    }

    /** A repeating bill (rent, internet, software): a draft is created each time it falls due. */
    public function saveRecurringRule(array $input, User $by): RecurringExpenseRule
    {
        $data = Validator::make($input, [
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')],
            'description' => ['required', 'string', 'max:255'],
            'account' => ['required', Rule::exists('accounts', 'code')->where('book', Account::GALA)->where('type', 'expense')],
            'cost_centre' => ['nullable', Rule::in(CompanyExpense::COST_CENTRES)],
            'net' => ['required', 'regex:/^\d{1,11}(\.\d{1,2})?$/'],
            'vat_treatment' => ['required', Rule::enum(VatTreatment::class)],
            'frequency' => ['required', Rule::in(array_keys(RecurringExpenseRule::FREQUENCIES))],
            'next_due' => ['required', 'date_format:Y-m-d'],
            'due_day' => ['nullable', 'integer', 'between:1,28'],
            'bank_pattern' => ['nullable', 'string', 'min:5', 'max:100'],
        ])->validate();
        $data['bank_pattern'] = filled($data['bank_pattern'] ?? null) ? mb_strtoupper(trim($data['bank_pattern'])) : null;
        $data['due_day'] = filled($data['due_day'] ?? null) ? (int) $data['due_day'] : null;

        return RecurringExpenseRule::create(['account_id' => Account::of(Account::GALA, $data['account'])->id, 'created_by' => $by->id] + collect($data)->except('account')->all());
    }

    public function toggleRecurringRule(RecurringExpenseRule $rule): RecurringExpenseRule
    {
        $rule->update(['active' => ! $rule->active]);

        return $rule;
    }

    /**
     * Create a draft for every recurring rule that has fallen due. The draft still needs the real invoice.
     *
     * @return list<CompanyExpense>
     */
    public function generateRecurring(?string $asOf = null): array
    {
        $asOf ??= Dubai::today()->toDateString();
        $created = [];

        RecurringExpenseRule::where('active', true)->whereDate('next_due', '<=', $asOf)->with('account')->orderBy('id')->get()
            ->each(function (RecurringExpenseRule $rule) use ($asOf, &$created) {
                while ($rule->next_due->format('Y-m-d') <= $asOf) {
                    // The month's bill may already be booked ("Mark paid" on the recurring screen, or booked from the bank).
                    $number = sprintf('REC-%d-%s', $rule->id, $rule->next_due->format('Y-m'));
                    if (CompanyExpense::where('recurring_expense_rule_id', $rule->id)->where('supplier_invoice_no', $number)->where('status', '!=', CompanyExpense::REVERSED)->exists()) {
                        $rule->update(['next_due' => $rule->next_due->toImmutable()->addMonthsNoOverflow(RecurringExpenseRule::FREQUENCIES[$rule->frequency])]);

                        continue;
                    }

                    $created[] = $this->saveDraft([
                        'supplier_id' => $rule->supplier_id,
                        'supplier_invoice_no' => $number,
                        'invoice_date' => $rule->next_due->format('Y-m-d'),
                        'cost_centre' => $rule->cost_centre,
                        'notes' => 'Recurring: due '.$rule->next_due->format('d M Y').'. Attach the actual invoice and check the amounts before posting.',
                        'recurring_expense_rule_id' => $rule->id,
                        'lines' => [['description' => $rule->description, 'account' => $rule->account->code, 'vat_treatment' => $rule->vat_treatment->value, 'net' => $rule->net]],
                    ]);

                    $rule->update(['next_due' => $rule->next_due->toImmutable()->addMonthsNoOverflow(RecurringExpenseRule::FREQUENCIES[$rule->frequency])]);
                }
            });

        return $created;
    }

    // ------------------------------------------------------------------------------------------

    /** Validate and price the lines. Amounts come in the invoice currency; AED is rounded half-up to the fil. */
    private function lines(array $rows, string $rate): array
    {
        $vatBp = Money::basisPoints($this->settings->get('vat_rate'));
        $rateMicro = (int) round(((float) $rate) * 1_000_000);
        $lines = [];

        foreach (array_values($rows) as $i => $row) {
            if (blank($row['description'] ?? null) && blank($row['net'] ?? null) && blank($row['account'] ?? null)) {
                continue;
            }

            $n = $i + 1;
            $data = Validator::make($row, [
                'description' => ['required', 'string', 'max:255'],
                'account' => ['required', Rule::exists('accounts', 'code')->where('book', Account::GALA)->where('type', 'expense')],
                'vat_treatment' => ['required', Rule::enum(VatTreatment::class)],
                'net' => ['required', 'regex:/^\d{1,11}(\.\d{1,2})?$/'],
                'vat' => ['nullable', 'regex:/^\d{1,11}(\.\d{1,2})?$/'],
            ], [], ['description' => "line {$n} description", 'account' => "line {$n} category", 'vat_treatment' => "line {$n} VAT treatment", 'net' => "line {$n} net amount", 'vat' => "line {$n} VAT"])->validate();

            $treatment = VatTreatment::from($data['vat_treatment']);
            $netFcy = Money::fils($data['net']);
            $netAed = Money::ratio($netFcy, $rateMicro, 1_000_000);
            $expectedFcy = Money::ratio($netFcy, $vatBp, 10000);

            if ($treatment->supplierChargesVat()) {
                $vatFcy = filled($data['vat'] ?? null) ? Money::fils($data['vat']) : $expectedFcy;

                if (abs($vatFcy - $expectedFcy) > self::VAT_TOLERANCE_FILS) {
                    throw ValidationException::withMessages(['lines' => "Line {$n}: the VAT is not ".$this->settings->get('vat_rate').'% of the net amount. Split the line by VAT treatment, or correct the amounts.']);
                }
                $vatAed = Money::ratio($vatFcy, $rateMicro, 1_000_000);
            } else {
                if (filled($data['vat'] ?? null) && Money::fils($data['vat']) !== 0) {
                    throw ValidationException::withMessages(['lines' => "Line {$n}: \"{$treatment->label()}\" has no supplier VAT. Leave the VAT empty."]);
                }
                $vatFcy = 0;
                // Reverse charge and imports: Gala accounts for the VAT itself, on the AED value.
                $vatAed = $treatment->selfAccounted() ? Money::ratio($netAed, $vatBp, 10000) : 0;
            }

            $lines[] = [
                'description' => trim($data['description']),
                'account' => Account::of(Account::GALA, $data['account']),
                'treatment' => $treatment,
                'net_fcy' => Money::decimal($netFcy), 'vat_fcy' => Money::decimal($vatFcy),
                'net_fils' => $netAed, 'vat_fils' => $vatAed,
                'vat_rate' => $treatment->supplierChargesVat() || $treatment->selfAccounted() ? $this->settings->get('vat_rate') : '0.00',
            ];
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line.']);
        }

        return $lines;
    }

    private function invoiceKey(?string $number): ?string
    {
        $key = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $number));

        return $key === '' ? null : $key;
    }

    /** [RULE] The same supplier (or the same supplier TRN) and invoice number cannot be booked twice. */
    private function assertNotDuplicate(Supplier $supplier, ?string $key, ?CompanyExpense $except): void
    {
        if ($key === null) {
            return;
        }

        $same = Supplier::where('id', $supplier->id)->when($supplier->trn, fn ($q) => $q->orWhere('trn', $supplier->trn))->pluck('id');

        $duplicate = CompanyExpense::whereIn('supplier_id', $same)->where('invoice_key', $key)->where('status', '!=', CompanyExpense::REVERSED)
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))->first();

        if ($duplicate) {
            throw ValidationException::withMessages(['supplier_invoice_no' => "This supplier's invoice {$duplicate->supplier_invoice_no} is already booked as {$duplicate->ref}."]);
        }
    }

    private function guard(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (PeriodLockedException $e) {
            throw ValidationException::withMessages(['date' => $e->getMessage()]);
        }
    }
}
