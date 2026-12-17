<?php

namespace App\Services\Expenses;

use App\Enums\AttachmentType;
use App\Enums\VatTreatment;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankLine;
use App\Models\BankMatchRule;
use App\Models\CompanyExpense;
use App\Models\ExpectedMovement;
use App\Models\Landlord;
use App\Models\Payout;
use App\Models\Property;
use App\Models\RecurringExpenseRule;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Bank\BankMatching;
use App\Services\Bank\ExpectedMovements;
use App\Services\MasterData\AttachmentService;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Recurring company expenses, month by month (Owner, 2026-12-16): Hostaway, PriceLabs, the revenue manager and
 * the accountant on the 15th, SwiftStay on the 25th, and whatever else repeats on the bank statement.
 *
 * Each rule has the day it is due and the words that identify it on the bank statement. For every month the
 * screen shows each rule as paid, in the bank but not booked, or due. "Mark paid" books and pays the month's
 * expense in one step; a bank statement upload then links its line to that payment. When the bank line comes
 * first, the posted expense is suggested on the line (it names the rule's bank words) for one-click confirm,
 * or "Book from bank" books the expense at the bank amount and matches the line at once.
 *
 * [RULE] A recurring expense may be posted before its invoice is attached; it is flagged "invoice missing"
 * until one is. Input VAT is still only recovered on an attached tax invoice.
 */
class RecurringExpenses
{
    /** Bank narrative words that say nothing about who was paid. */
    private const NOISE = ['TRANSFER', 'TRF', 'PAYMENT', 'PAY', 'POS', 'PURCHASE', 'IBAN', 'REF', 'AED', 'USD', 'FT', 'TT', 'ONLINE', 'BANKING',
        'INWARD', 'OUTWARD', 'CARD', 'DEBIT', 'VISA', 'MASTERCARD', 'MASTER', 'INTERNET', 'MOBILE', 'FUNDS', 'FUND', 'TO', 'FROM', 'THE', 'AND', 'FOR', 'LLC',
        'FZE', 'FZCO', 'FZ', 'LTD', 'INC', 'CO', 'DUBAI', 'UAE', 'AE', 'ARE', 'DXB', 'UNITED', 'ARAB', 'EMIRATES', 'NO', 'ID', 'TXN', 'TRN', 'IPP', 'IPI',
        'DR', 'CR', 'CHG', 'CHARGES', 'FEE', 'LOCAL', 'INTL', 'INTERNATIONAL', 'SWIFT', 'NEFT', 'BEN', 'BENEFICIARY', 'REMITTANCE', 'SALARY', 'WPS',
        'STANDING', 'ORDER', 'SO', 'DD', 'DIRECT', 'MONTHLY', 'SUBSCRIPTION', 'WWW', 'COM', 'HTTPS', 'HTTP', 'NET', 'APPLE', 'GOOGLE'];

    /**
     * Payees Gala pays every month that are recognised by name (Owner, 2026-12-16). Only these are set up
     * automatically; anything else found on the statement is offered on the screen for a person to confirm.
     */
    public const KNOWN = [
        'HOSTAWAY' => ['account' => '6020', 'country' => 'US', 'name' => 'Hostaway', 'day' => 15],
        'PRICELABS' => ['account' => '6020', 'country' => 'US', 'name' => 'PriceLabs', 'day' => 15],
        'SWIFTSTAY' => ['account' => '6020', 'country' => 'AE', 'name' => 'SwiftStay', 'day' => 25],
        'DIGITALBLUE' => ['account' => '6020', 'country' => 'AE', 'name' => 'SwiftStay', 'day' => 25], // paid to Digital Blue Project Management on 8981
    ];

    /** Words that are never a payee on their own: rent, owners, generic banking. */
    private const GENERIC = ['PAYMENTS', 'ACCOUNT', 'ACCOUNTS', 'MAINTENANCE', 'RENT', 'RENTAL', 'OWNER', 'OWNERS', 'LANDLORD', 'PAYOUT', 'PAYOUTS',
        'APARTMENT', 'APT', 'UNIT', 'VILLA', 'TOWER', 'RESIDENCE', 'BUILDING', 'BOOKING', 'BOOKINGS', 'GUEST', 'REFUND', 'DEPOSIT', 'CASH', 'CHEQUE',
        'CHQ', 'ATM', 'WITHDRAWAL', 'EXPENSE', 'EXPENSES', 'MONTH', 'NOVEMBER', 'OCTOBER', 'DECEMBER', 'JANUARY', 'FEBRUARY', 'MARCH', 'APRIL', 'MAY',
        'JUNE', 'JULY', 'AUGUST', 'SEPTEMBER', 'MR', 'MRS', 'MS', 'MISS', 'SERVICES', 'SERVICE', 'TRADING', 'GENERAL', 'GROUP', 'HOLDING', 'HOLDINGS',
        'HOLIDAY', 'HOLIDAYS', 'HOMES', 'HOME', 'MONEY', 'ADMIN', 'COMMISSION', 'COMPUTER', 'CUSTOMER', 'CUSTOMERS', 'INTL', 'CORR', 'CORRESPONDENT',
        'PURPOSE', 'GOODS', 'FAMILY', 'SUPPORT', 'FUND', 'GEN', 'BANK', 'BANCO', 'BANQUE', 'NATIONAL'];

    public function __construct(
        private ExpenseService $expenses,
        private ExpectedMovements $expected,
        private BankMatching $matching,
        private AttachmentService $attachments,
    ) {}

    // ---- The month -------------------------------------------------------------------------------

    /** Every active rule for the month, with its state. */
    public function month(string $month): array
    {
        $start = $this->parse($month);
        $today = Dubai::today();
        $rows = [];

        foreach (RecurringExpenseRule::where('active', true)->with(['supplier', 'account'])->orderBy('due_day')->orderBy('id')->get() as $rule) {
            if (! $this->fallsIn($rule, $start)) {
                continue;
            }

            $due = $this->dueDate($rule, $start);
            $expense = $this->expenseFor($rule, $start);
            $line = $this->bankLineFor($rule, $due, $expense);

            $state = match (true) {
                $expense?->isPaid() => 'paid',
                $line !== null && $line->status === 'matched' => 'paid_in_bank',
                $line !== null => 'in_bank',
                $expense?->status === CompanyExpense::POSTED => $today->greaterThan($due) ? 'overdue' : 'booked',
                $today->greaterThan($due) => 'overdue',
                $today->greaterThanOrEqualTo($due->subDays(5)) => 'due',
                default => 'upcoming',
            };

            $rows[] = [
                'rule' => $rule, 'due' => $due, 'expense' => $expense, 'line' => $line, 'state' => $state,
                'amount' => $expense ? Money::fils($expense->gross) : ($line ? abs(Money::fils($line->amount)) : $this->ruleGross($rule)),
                'invoice_missing' => $expense !== null && $expense->status !== CompanyExpense::DRAFT && ! $expense->attachments()->current()->exists(),
            ];
        }

        return [
            'month' => $start->format('Y-m'), 'label' => $start->format('F Y'), 'rows' => $rows,
            'totals' => [
                'expected' => array_sum(array_column($rows, 'amount')),
                'paid' => array_sum(array_map(fn ($r) => in_array($r['state'], ['paid', 'paid_in_bank'], true) ? $r['amount'] : 0, $rows)),
                'open' => count(array_filter($rows, fn ($r) => in_array($r['state'], ['due', 'overdue', 'booked', 'in_bank'], true))),
            ],
        ];
    }

    /**
     * The "Mark paid" button: books the month's expense (if it is not booked yet) and records its payment.
     *
     * @param  array<string, mixed>  $input  amount, paid_on, reference, bank_account_id
     */
    public function markPaid(RecurringExpenseRule $rule, string $month, array $input, ?UploadedFile $invoice, User $by): CompanyExpense
    {
        $start = $this->parse($month);
        $data = Validator::make($input, [
            'amount' => ['nullable', 'regex:/^\d{1,11}(\.\d{1,2})?$/'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Dubai::today()->toDateString()],
            'reference' => ['nullable', 'string', 'max:100'],
            'bank_account_id' => ['nullable', 'exists:bank_accounts,id'],
        ], ['paid_on.before_or_equal' => 'A payment cannot be dated in the future.'])->validate();

        $bank = $this->bank($data['bank_account_id'] ?? null);
        $gross = filled($data['amount'] ?? null) ? Money::fils($data['amount']) : null;

        return DB::transaction(function () use ($rule, $start, $data, $bank, $gross, $invoice) {
            $expense = $this->book($rule, $start, $gross, $invoice);
            if ($expense->isPaid()) {
                throw ValidationException::withMessages(['paid_on' => "{$expense->ref} is already paid."]);
            }

            return $this->expenses->pay($expense, $data['paid_on'], filled($data['reference'] ?? null) ? $data['reference'] : $this->reference($rule, $start), $bank);
        });
    }

    /** Book the month's expense at the bank line's amount and match the line to it. */
    public function bookFromBank(RecurringExpenseRule $rule, BankLine $line, User $by): CompanyExpense
    {
        if ($line->status === 'matched' || Money::fils($line->amount) >= 0) {
            throw ValidationException::withMessages(['line' => 'That bank line is already matched, or is not money out.']);
        }

        $start = CarbonImmutable::parse($line->bankDate())->startOfMonth();
        $expense = DB::transaction(fn () => $this->book($rule, $start, abs(Money::fils($line->amount)), null, $line->bankDate()));

        $this->expected->sync();
        $movement = ExpectedMovement::where('key', "exp:{$expense->id}")->first();
        if ($movement === null) {
            throw ValidationException::withMessages(['line' => "{$expense->ref} was booked, but it is not in the expected payments. Match the line on the Match review screen."]);
        }

        $this->matching->confirm($line, ['parts' => [['expected_id' => $movement->id, 'amount' => Money::fils($line->amount)]]], $by);

        return $expense->fresh();
    }

    /** Book, and match, every month's bank line that is waiting for a rule (Oct–Dec backfill, or after an upload). */
    public function bookAllFromBank(User $by, ?string $from = null): array
    {
        $done = [];
        $start = $this->parse($from ?? Dubai::today()->subMonths(3)->format('Y-m'));

        for ($m = $start; $m->lessThanOrEqualTo(Dubai::today()); $m = $m->addMonthNoOverflow()) {
            foreach ($this->month($m->format('Y-m'))['rows'] as $row) {
                if ($row['state'] === 'in_bank') {
                    try {
                        $done[] = ['rule' => $row['rule']->description, 'month' => $m->format('Y-m'), 'expense' => $this->bookFromBank($row['rule'], $row['line'], $by)->ref, 'error' => null];
                    } catch (ValidationException $e) {
                        $done[] = ['rule' => $row['rule']->description, 'month' => $m->format('Y-m'), 'expense' => null, 'error' => collect($e->errors())->flatten()->first()];
                    }
                }
            }
        }

        return $done;
    }

    // ---- Detection from the bank statement -------------------------------------------------------

    /**
     * Payees that were paid in at least two different months at a similar amount and day.
     *
     * @return list<array{key: string, name: string, pattern: string, months: list<string>, count: int, amount: int, min: int, max: int, day: int, account: string, country: string, lines: list<int>, rule: ?RecurringExpenseRule}>
     */
    public function detect(?string $since = null): array
    {
        $since ??= Dubai::today()->subMonths(12)->toDateString();
        $skip = ['owner_payout', 'govt_fees', 'vat_payment', 'fee_transfer', 'channel_payout'];

        // Never a recurring bill: anything naming an owner, an owner's bank account holder or a property, or a recorded payout.
        $people = Landlord::get(['legal_name', 'bank_account_name'])->flatMap(fn ($l) => [$l->legal_name, $l->bank_account_name])
            ->merge(Property::pluck('official_name'))
            ->flatMap(fn ($n) => $this->tokens((string) $n))->filter(fn ($t) => strlen($t) >= 4)->unique()->flip();
        $payouts = Payout::where('status', Payout::RECORDED)->get(['amount', 'paid_on']);

        $lines = BankLine::whereNotNull('bank_account_id')->where('amount', '<', 0)->whereDate('booked_on', '>=', $since)
            ->with(['matches.expected', 'matches.journalEntry'])->orderBy('booked_on')->get()
            ->reject(fn (BankLine $l) => $l->matches->contains(fn ($m) => $m->category === 'transfer' || in_array($m->expected?->source, $skip, true)
                || ($m->details['payout_id'] ?? null) || ($m->journalEntry?->stage === 'S8')))
            ->reject(fn (BankLine $l) => $payouts->contains(fn ($p) => $p->amount === number_format(abs((float) $l->amount), 2, '.', '')
                && abs($p->paid_on->diffInDays($l->booked_on, false)) <= 3));

        // Suppliers already found by their bank words (the cleaning company) are not recurring bills.
        $supplierWords = Supplier::whereNotNull('bank_pattern')->pluck('bank_pattern')->map(fn ($p) => BankMatchRule::normalise($p))->filter();

        $groups = [];
        foreach ($lines as $line) {
            $squashed = BankMatchRule::normalise($line->narrative());
            if ($supplierWords->contains(fn ($w) => str_contains($squashed, $w))) {
                continue;
            }
            $known = collect(array_keys(self::KNOWN))->first(fn ($k) => str_contains($squashed, $k));
            if ($known) {
                $groups[$known][] = $line;

                continue;
            }

            $words = $this->tokens($line->narrative());
            // Purpose "rent payments (for holiday homes)" is how owner payouts go out, local or international.
            if (str_contains($squashed, 'RENTPAYMENT') || str_contains($squashed, 'HOLIDAYHOME') || collect($words)->contains(fn ($t) => $people->has($t))) {
                continue; // names an owner or a property: an owner payout or rent, not a company bill
            }
            // Bank codes (BIC/SWIFT such as BJIOMXMLXXX) and payment purpose words never name a payee.
            // Bank charges (transfer, correspondent bank, VAT on charges) belong with the payment they were charged on.
            if (array_intersect($words, ['CHARGE', 'CHARGES', 'CHG', 'CHGS', 'CORR', 'CORRESPONDENT', 'COMMISSION']) !== [] || abs((float) $line->amount) <= 100) {
                continue;
            }
            $tokens = $this->payeeWords($line->narrative());
            if (count($tokens) === 0) {
                continue;
            }
            $groups[implode(' ', array_slice($tokens, 0, 2))][] = $line;
        }

        $rules = RecurringExpenseRule::whereNotNull('bank_pattern')->get();
        $out = [];

        foreach ($groups as $key => $group) {
            $group = collect($group);
            $known = self::KNOWN[$key] ?? null;
            $months = $group->map(fn ($l) => $l->booked_on->format('Y-m'))->unique()->values();
            if ($months->count() < ($known ? 1 : 2)) {
                continue;
            }

            // One payment a month (the largest when a month has two).
            $monthly = $group->groupBy(fn ($l) => $l->booked_on->format('Y-m'))->map(fn ($g) => $g->sortBy(fn ($l) => Money::fils($l->amount))->first());
            $amounts = $monthly->map(fn ($l) => abs(Money::fils($l->amount)))->sort()->values();
            $days = $monthly->map(fn ($l) => (int) $l->booked_on->format('j'))->sort()->values();
            [$min, $max] = [$amounts->first(), $amounts->last()];

            // Anything not named: same day of the month (within 5 days), amount within 20%, at most one payment a month.
            if (! $known && ($min === 0 || $max > $min * 1.2 || $days->last() - $days->first() > 5 || $group->count() > $months->count())) {
                continue;
            }

            $pattern = $known ? $key : $this->pattern($key, $group);
            $out[] = [
                'key' => $key, 'known' => $known !== null,
                'name' => $known['name'] ?? ucwords(strtolower($key)),
                'pattern' => $pattern,
                'months' => $months->all(), 'count' => $monthly->count(),
                'amount' => $amounts[intdiv($amounts->count(), 2)], 'min' => $min, 'max' => $max,
                'day' => $days[intdiv($days->count(), 2)],
                'account' => $known['account'] ?? '6090', 'country' => $known['country'] ?? 'AE',
                'lines' => $group->pluck('id')->all(),
                'examples' => $group->take(3)->map(fn ($l) => $l->booked_on->format('d M').' '.$l->amount.' '.mb_substr($l->narrative(), 0, 80))->all(),
                'rule' => $rules->first(fn ($r) => str_contains(BankMatchRule::normalise($group->first()->narrative()), BankMatchRule::normalise($r->bank_pattern))),
            ];
        }

        usort($out, fn ($a, $b) => [$a['rule'] !== null, ! $a['known'], $a['day'], $a['name']] <=> [$b['rule'] !== null, ! $b['known'], $b['day'], $b['name']]);

        return $out;
    }

    /** Words that can name a payee: no generic, banking or purpose words, no bank codes. */
    private function payeeWords(string $text): array
    {
        return array_values(array_filter($this->tokens($text), fn ($t) => strlen($t) >= 4 && ! in_array($t, self::GENERIC, true) && ! $this->bankCode($t)));
    }

    /** A BIC / SWIFT code (BJIOMXMLXXX): ends in XXX, or 8 or 11 letters with hardly any vowels. */
    private function bankCode(string $token): bool
    {
        return str_ends_with($token, 'XXX') || (in_array(strlen($token), [8, 11], true) && preg_match_all('/[AEIOU]/', $token) <= 2);
    }

    /** Outgoing bank lines around given days of the month, grouped by narration, to find a payee's bank words. */
    public function narrations(array $days = [13, 14, 15, 16, 17, 24, 25, 26, 27], ?string $since = null): array
    {
        $since ??= Dubai::today()->subMonths(4)->toDateString();

        return BankLine::whereNotNull('bank_account_id')->where('amount', '<', 0)->whereDate('booked_on', '>=', $since)->orderBy('booked_on')->get()
            ->filter(fn (BankLine $l) => in_array((int) $l->booked_on->format('j'), $days, true))
            ->map(fn (BankLine $l) => ['date' => $l->booked_on->toDateString(), 'amount' => $l->amount, 'status' => $l->status, 'narration' => mb_substr($l->narrative(), 0, 120)])
            ->values()->all();
    }

    /**
     * Turn a detected payee into a monthly rule. The VAT treatment is the person's choice; the default offered
     * is out of scope (Owner, 2026-12-16: foreign software suppliers charge their own VAT).
     *
     * @param  array<string, mixed>  $input  name, pattern, amount, day, account, vat_treatment, country, first_month
     */
    public function createRule(array $input, User $by): RecurringExpenseRule
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'pattern' => ['required', 'string', 'min:5', 'max:100'],
            'amount' => ['required', 'regex:/^\d{1,11}(\.\d{1,2})?$/'],
            'day' => ['required', 'integer', 'between:1,28'],
            'account' => ['required', 'exists:accounts,code'],
            'vat_treatment' => ['required', 'string'],
            'country' => ['nullable', 'regex:/^[A-Z]{2}$/'],
            'first_month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ])->validate();

        $treatment = VatTreatment::from($data['vat_treatment']);
        $country = $data['country'] ?? 'AE';

        return DB::transaction(function () use ($data, $treatment, $country, $by) {
            $supplier = Supplier::whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])->first()
                ?? app(SupplierService::class)->save(['name' => $data['name'], 'country' => $country, 'emirate' => $country === 'AE' ? 'Dubai' : null,
                    'notes' => 'Created from a recurring payment on the bank statement.']);

            $first = $this->parse($data['first_month'] ?? Dubai::today()->format('Y-m'));
            $gross = Money::fils($data['amount']);
            $net = $treatment === VatTreatment::StandardRecoverable || $treatment === VatTreatment::StandardNonRecoverable
                ? Money::ratio($gross, 100, 105) : $gross;

            $rule = $this->expenses->saveRecurringRule([
                'supplier_id' => $supplier->id, 'description' => $data['name'].' (monthly)', 'account' => $data['account'],
                'net' => Money::decimal($net), 'vat_treatment' => $treatment->value, 'frequency' => 'monthly',
                'next_due' => $first->day((int) $data['day'])->toDateString(),
            ], $by);
            $rule->update(['due_day' => (int) $data['day'], 'bank_pattern' => mb_strtoupper(trim($data['pattern']))]);

            return $rule;
        });
    }

    // ---- Shared ----------------------------------------------------------------------------------

    /** The expense for the rule's month, booked now if it is not booked yet (posted, ready to pay). */
    private function book(RecurringExpenseRule $rule, CarbonImmutable $start, ?int $gross, ?UploadedFile $invoice, ?string $date = null): CompanyExpense
    {
        $rule->loadMissing('account');
        $expense = $this->expenseFor($rule, $start);
        $date ??= min($this->dueDate($rule, $start)->toDateString(), Dubai::today()->toDateString());
        $gross ??= $this->ruleGross($rule);
        $treatment = $rule->vat_treatment;
        $net = in_array($treatment, [VatTreatment::StandardRecoverable, VatTreatment::StandardNonRecoverable], true) ? Money::ratio($gross, 100, 105) : $gross;

        if ($expense === null) {
            $expense = $this->expenses->saveDraft([
                'supplier_id' => $rule->supplier_id,
                'supplier_invoice_no' => $this->reference($rule, $start),
                'invoice_date' => $date,
                'cost_centre' => $rule->cost_centre,
                'recurring_expense_rule_id' => $rule->id,
                'notes' => 'Recurring: '.$rule->description.', '.$start->format('F Y').'. Attach the invoice when it arrives.',
                'lines' => [['description' => $rule->description.', '.$start->format('F Y'), 'account' => $rule->account->code, 'vat_treatment' => $treatment->value, 'net' => Money::decimal($net)]],
            ], null, $invoice);
        } elseif ($invoice) {
            $this->attachments->store($invoice, $expense, AttachmentType::SupplierInvoice);
        }

        if ($expense->status === CompanyExpense::DRAFT) {
            $expense = $this->expenses->post($expense, true);
        }

        return $expense->fresh();
    }

    /** The month's expense for the rule: booked by this screen, or a draft the daily run created. */
    public function expenseFor(RecurringExpenseRule $rule, CarbonImmutable $start): ?CompanyExpense
    {
        $end = $start->endOfMonth()->toDateString();

        return CompanyExpense::where('recurring_expense_rule_id', $rule->id)->where('status', '!=', CompanyExpense::REVERSED)
            ->where(fn ($q) => $q->where('supplier_invoice_no', $this->reference($rule, $start))
                ->orWhereBetween('invoice_date', [$start->toDateString(), $end])
                ->orWhere(fn ($q) => $q->whereNull('invoice_date')->whereBetween('created_at', [$start->toDateString(), $end.' 23:59:59'])))
            ->orderBy('id')->first();
    }

    /** The bank line that pays the rule this month: its words, within 12 days of the due date, amount within 35%. */
    private function bankLineFor(RecurringExpenseRule $rule, CarbonImmutable $due, ?CompanyExpense $expense): ?BankLine
    {
        if (blank($rule->bank_pattern)) {
            return null;
        }
        if ($expense?->payment_entry_id) {
            return null; // the payment is recorded; its bank line links to it on its own
        }

        $pattern = BankMatchRule::normalise($rule->bank_pattern);
        $gross = $expense ? Money::fils($expense->gross) : $this->ruleGross($rule);

        return BankLine::whereNotNull('bank_account_id')->where('amount', '<', 0)
            ->whereDate('booked_on', '>=', $due->subDays(12)->toDateString())->whereDate('booked_on', '<=', $due->addDays(12)->toDateString())
            ->orderBy('booked_on')->get()
            ->filter(fn (BankLine $l) => str_contains(BankMatchRule::normalise($l->narrative()), $pattern))
            ->sortBy(fn (BankLine $l) => [abs(abs(Money::fils($l->amount)) - $gross), abs(CarbonImmutable::parse($l->bankDate())->diffInDays($due))])
            ->first();
    }

    public function dueDate(RecurringExpenseRule $rule, CarbonImmutable $start): CarbonImmutable
    {
        $day = $rule->due_day ?? (int) $rule->next_due->format('j');

        return $start->day(min($day, $start->daysInMonth));
    }

    /** Monthly rules every month; quarterly and yearly ones in the months their schedule lands on. */
    private function fallsIn(RecurringExpenseRule $rule, CarbonImmutable $start): bool
    {
        $every = RecurringExpenseRule::FREQUENCIES[$rule->frequency] ?? 1;
        $anchor = $rule->next_due->toImmutable()->startOfMonth();
        $diff = ($start->year - $anchor->year) * 12 + ($start->month - $anchor->month);

        return $every === 1 || $diff % $every === 0;
    }

    private function ruleGross(RecurringExpenseRule $rule): int
    {
        $net = Money::fils($rule->net);

        return in_array($rule->vat_treatment, [VatTreatment::StandardRecoverable, VatTreatment::StandardNonRecoverable], true)
            ? $net + Money::ratio($net, 5, 100) : $net;
    }

    private function reference(RecurringExpenseRule $rule, CarbonImmutable $start): string
    {
        return sprintf('REC-%d-%s', $rule->id, $start->format('Y-m'));
    }

    private function bank(?int $id): string
    {
        $account = $id ? BankAccount::find($id) : (BankAccount::where('active', true)->where('type', BankAccount::COMBINED)->first()
            ?? BankAccount::where('active', true)->where('type', BankAccount::OPERATING)->first());

        return $account?->glCode() ?? Account::BANK_OPERATING;
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        $words = preg_split('/[^A-Z]+/', strtoupper($text), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter($words, fn ($w) => strlen($w) >= 3 && ! in_array($w, self::NOISE, true)));
    }

    private function pattern(string $key, Collection $group): string
    {
        if (! str_contains($key, ' ')) {
            return $key;
        }

        // The longest word every line shares.
        $sets = $group->map(fn ($l) => $this->payeeWords($l->narrative()));
        $common = array_values(array_intersect(...$sets->all()));
        usort($common, fn ($a, $b) => strlen($b) <=> strlen($a));

        return $common[0] ?? explode(' ', $key)[0];
    }

    private function parse(string $month): CarbonImmutable
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw ValidationException::withMessages(['month' => 'Give the month as YYYY-MM.']);
        }

        return CarbonImmutable::parse($month.'-01', config('gala.timezone'))->startOfDay();
    }
}
