<?php

namespace App\Services\Vat;

use App\Enums\VatTreatment;
use App\Models\CompanyExpense;
use App\Models\JournalEntry;
use App\Models\VatReturn;
use App\Services\Ledger\JournalPairService as J;
use App\Services\PeriodLocks;
use App\Services\Settings;
use App\Support\Dubai;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Which VAT return a company expense's input VAT is claimed in (Owner, 2026-12-19).
 *
 * [RULE] FTA: input VAT is recovered in the return for the period the tax invoice was received (and the
 * supplier is to be paid within six months), or in the next period. Later than that needs a voluntary
 * disclosure, so such VAT is never put in Box 9 here (setting input_vat_claim_rule).
 *
 * Ledger: when the claim period is the period the expense was posted in, the VAT is posted to 1300 as before.
 * Otherwise it is posted to 1305 Input VAT – awaiting claim, and a VATR entry moves it to 1300 inside the claim
 * period, so Box 9 always ties to 1300. A claim is locked once its return is filed: it cannot move or be claimed again.
 */
class InputVatClaims
{
    public const IN_PERIOD = 'in_period';

    public const NEXT_PERIOD = 'next_period';

    public const LATE = 'late_period';

    public const DISCLOSURE = 'voluntary_disclosure';

    public const CLAIMED_OUTSIDE = 'claimed_outside';

    public const NO_VAT = 'no_vat';

    public const BASES = [
        self::IN_PERIOD => 'Period the invoice was received',
        self::NEXT_PERIOD => 'Next period (allowed carry-over)',
        self::LATE => 'Later period (outside the FTA window)',
        self::DISCLOSURE => 'Not claimed: needs a voluntary disclosure',
        self::CLAIMED_OUTSIDE => 'Already claimed in a return filed outside this system',
        self::NO_VAT => 'No recoverable VAT',
    ];

    /** Months after the invoice date by which the supplier must be paid, or the input VAT is repaid. */
    public const PAY_WITHIN_MONTHS = 6;

    public function __construct(private VatReturnBuilder $vat, private Settings $settings, private J $journals, private PeriodLocks $locks) {}

    /** Recoverable input VAT on the expense, in fils. */
    public function recoverable(CompanyExpense $expense): int
    {
        return (int) $expense->lines->filter(fn ($l) => $l->vat_treatment === VatTreatment::StandardRecoverable)->sum(fn ($l) => Money::fils($l->vat));
    }

    /** The period the claim window opens: the later of the invoice date and the day the invoice was received. */
    public function eligibleFrom(CompanyExpense $expense): ?string
    {
        $dates = array_filter([$expense->invoice_date?->toDateString(), $expense->received_on?->toDateString()]);

        return $dates === [] ? null : $this->vat->periodFor(max($dates));
    }

    public function next(string $period): string
    {
        return $this->vat->periodFor($this->vat->period($period)['to']->addDay());
    }

    /** A period is closed when its return was filed, or when it was filed outside this system. */
    public function isClosed(string $period): bool
    {
        if ($period < (string) $this->settings->get('vat_first_return_in_app')) {
            return true;
        }

        return VatReturn::where('entity_type', VatReturn::GALA)->where('period', $period)->whereIn('status', [VatReturn::FILED, VatReturn::PAID])->exists();
    }

    /**
     * The periods the VAT may be claimed in now, earliest first, each with its basis.
     *
     * @return array<string, string> period => basis
     */
    public function options(CompanyExpense $expense, ?string $postingDate = null): array
    {
        $first = $this->eligibleFrom($expense);
        $postingDate ??= $expense->posted_on?->toDateString();
        if ($first === null || $postingDate === null || $this->recoverable($expense) === 0) {
            return [];
        }

        $rule = (string) $this->settings->get('input_vat_claim_rule');
        $posting = $this->vat->periodFor($postingDate);
        $current = $this->vat->periodFor(Dubai::today());

        if ($rule === 'posting_period') {
            return $this->isClosed($posting) ? [] : [$posting => self::IN_PERIOD];
        }

        $options = [];
        for ($p = $first, $i = 0; $p <= $current && $i < 40; $p = $this->next($p), $i++) {
            $basis = match ($i) {
                0 => self::IN_PERIOD,
                1 => self::NEXT_PERIOD,
                default => self::LATE,
            };
            if ($basis === self::LATE && $rule === 'fta_window') {
                break;
            }
            if ($p >= $posting && ! $this->isClosed($p)) {
                $options[$p] = $basis;
            }
        }

        return $options;
    }

    /** What a new posting claims: the earliest open period allowed, or none (voluntary disclosure). @return array{0: ?string, 1: string} */
    public function default(CompanyExpense $expense, string $postingDate): array
    {
        if ($this->recoverable($expense) === 0) {
            return [null, self::NO_VAT];
        }
        $options = $this->options($expense, $postingDate);

        return $options === [] ? [null, self::DISCLOSURE] : [array_key_first($options), reset($options)];
    }

    /** The account the posting debits the recoverable VAT to. */
    public function postingAccount(?string $claimPeriod, string $postingDate): string
    {
        return $claimPeriod !== null && $claimPeriod === $this->vat->periodFor($postingDate) ? '1300' : '1305';
    }

    /** After posting: move the VAT from 1305 into the claim period, or to opening balances if claimed outside. */
    public function afterPosting(CompanyExpense $expense): void
    {
        $period = $expense->vat_claim_period;
        if ($period !== null && $period !== $this->vat->periodFor($expense->posted_on->toDateString())) {
            $this->move($expense, '1300', '1305', $this->claimDate($period, $expense->posted_on->toDateString()), "{$expense->register_no}: input VAT claimed in {$period}");
        }
    }

    /**
     * Change the period the VAT is claimed in, or mark it not claimed here (voluntary disclosure) or already
     * claimed in a return filed outside this system. Refused once the current claim's return is filed.
     */
    public function change(CompanyExpense $expense, string $target, ?string $note): CompanyExpense
    {
        return DB::transaction(function () use ($expense, $target, $note) {
            $expense = CompanyExpense::whereKey($expense->id)->lockForUpdate()->firstOrFail()->load('lines');

            if ($expense->status !== CompanyExpense::POSTED) {
                throw ValidationException::withMessages(['claim' => 'Only a posted expense\'s VAT claim can be changed.']);
            }
            if ($this->recoverable($expense) === 0) {
                throw ValidationException::withMessages(['claim' => 'This expense has no recoverable VAT.']);
            }
            if ($this->isFiled($expense)) {
                throw ValidationException::withMessages(['claim' => "The VAT on {$expense->register_no} was claimed in the {$expense->vat_claim_period} return, which is filed. It cannot be moved or claimed again."]);
            }

            $options = $this->options($expense);
            [$period, $basis] = match ($target) {
                self::DISCLOSURE, self::CLAIMED_OUTSIDE => [null, $target],
                default => isset($options[$target]) ? [$target, $options[$target]]
                    : throw ValidationException::withMessages(['claim' => "The VAT cannot be claimed in {$target}. Open periods it may go in: ".($options === [] ? 'none' : implode(', ', array_keys($options))).'.']),
            };

            if (in_array($basis, [self::LATE, self::DISCLOSURE, self::CLAIMED_OUTSIDE], true) && blank($note)) {
                throw ValidationException::withMessages(['note' => 'Say why (for example the voluntary disclosure, or the return it was claimed in).']);
            }
            if ($period === $expense->vat_claim_period && $basis === $expense->vat_claim_basis) {
                return $expense;
            }

            $posting = $expense->posted_on->toDateString();
            $postingPeriod = $this->vat->periodFor($posting);

            // Take the VAT back out of its current claim, so it sits in 1305 again.
            $moves = $this->standingMoves($expense);
            foreach ($moves as $move) {
                $this->journals->reverse($move, $this->openOrFail($move->entry_date->toDateString()), 'VATR', "{$expense->register_no}: input VAT claim withdrawn",
                    ['source_type' => 'input_vat_claim', 'source_id' => $expense->id, 'details' => ['withdrawn' => true]]);
            }
            if ($moves->isEmpty() && $expense->vat_claim_period === $postingPeriod) {
                $this->move($expense, '1305', '1300', $this->openOrFail($posting), "{$expense->register_no}: input VAT claim withdrawn from {$postingPeriod}");
            }

            // Then put it where it now belongs.
            if ($period !== null) {
                $this->move($expense, '1300', '1305', $this->claimDate($period, $posting), "{$expense->register_no}: input VAT claimed in {$period}");
            } elseif ($basis === self::CLAIMED_OUTSIDE) {
                $this->move($expense, '3900', '1305', $this->unlockedOr($posting), "{$expense->register_no}: input VAT already claimed outside this system");
            }

            $expense->update(['vat_claim_period' => $period, 'vat_claim_basis' => $basis, 'vat_claim_note' => filled($note) ? mb_substr(trim($note), 0, 255) : null]);

            return $expense;
        });
    }

    /** On reversing the expense: undo the claim moves too, dated today, so 1300 and 1305 come back to nil. */
    public function reverseMoves(CompanyExpense $expense, string $date): void
    {
        foreach ($this->standingMoves($expense) as $move) {
            $this->journals->reverse($move, $date, 'VATR', "{$expense->register_no} reversed: input VAT claim reversed", ['source_type' => 'input_vat_claim', 'source_id' => $expense->id]);
        }
    }

    /** When a Gala return is filed, its claims are stamped with it. */
    public function stampFiled(VatReturn $return): int
    {
        return CompanyExpense::where('vat_claim_period', $return->period)->whereNull('vat_claim_return_id')->update(['vat_claim_return_id' => $return->id]);
    }

    public function isFiled(CompanyExpense $expense): bool
    {
        return $expense->vat_claim_return_id !== null || ($expense->vat_claim_period !== null && $this->isClosed($expense->vat_claim_period) && $expense->vat_claim_period >= (string) $this->settings->get('vat_first_return_in_app'));
    }

    /** Status for the register. @return array{key: string, label: string, tone: string} */
    public function status(CompanyExpense $expense): array
    {
        $basis = $expense->vat_claim_basis;

        return match (true) {
            $basis === null || $basis === self::NO_VAT => ['key' => 'no_vat', 'label' => 'No VAT to claim', 'tone' => 'slate'],
            $expense->status === CompanyExpense::REVERSED => ['key' => 'reversed', 'label' => 'Reversed', 'tone' => 'slate'],
            $basis === self::CLAIMED_OUTSIDE => ['key' => 'claimed_outside', 'label' => 'Claimed outside this system', 'tone' => 'slate'],
            $basis === self::DISCLOSURE => ['key' => 'disclosure', 'label' => 'Not claimed: voluntary disclosure needed', 'tone' => 'red'],
            $this->isFiled($expense) => ['key' => 'filed', 'label' => "Filed in {$expense->vat_claim_period}", 'tone' => 'green'],
            default => ['key' => 'scheduled', 'label' => "To claim in {$expense->vat_claim_period}", 'tone' => 'amber'],
        };
    }

    /**
     * The VAT-return events of an expense line: [date, sign, reversal] per event. Standard-rated lines follow the
     * claim (they are left out entirely when nothing is claimed here); other lines follow the posting date.
     *
     * @return list<array{0: string, 1: int, 2: bool}>
     */
    public function events(CompanyExpense $expense, VatTreatment $treatment): array
    {
        $posted = $expense->posted_on?->toDateString();
        $reversed = $expense->status === CompanyExpense::REVERSED ? $expense->journalEntry?->reversal?->entry_date?->toDateString() : null;
        if ($posted === null) {
            return [];
        }
        if (! $treatment->supplierChargesVat() || $expense->vat_claim_basis === null || $expense->vat_claim_basis === self::NO_VAT) {
            return array_values(array_filter([[$posted, 1, false], $reversed ? [$reversed, -1, true] : null]));
        }
        if ($expense->vat_claim_period === null) {
            return []; // voluntary disclosure, or claimed outside this system
        }

        $move = $this->standingMoves($expense, true)->first(fn (JournalEntry $e) => $e->lines->contains(fn ($l) => $l->account->code === '1300'));
        $claim = $move?->entry_date?->toDateString() ?? $posted;

        return array_values(array_filter([[$claim, 1, false], $reversed ? [$reversed, -1, true] : null]));
    }

    /** Supplier unpaid more than six months after the invoice date while its VAT is claimed. */
    public function unpaidTooLong(CompanyExpense $expense): bool
    {
        return $expense->status === CompanyExpense::POSTED && ! $expense->isPaid() && $expense->vat_claim_period !== null
            && $expense->invoice_date !== null && $expense->invoice_date->copy()->addMonths(self::PAY_WITHIN_MONTHS)->lessThan(Dubai::today());
    }

    /**
     * The claim entries that took the VAT out of 1305 (into 1300, or to 3900 when claimed outside) and still
     * stand. With $includeReversed the moves of a reversed expense are kept (to date its claim on the return);
     * withdrawn claims never count.
     */
    private function standingMoves(CompanyExpense $expense, bool $includeReversed = false): Collection
    {
        $entries = JournalEntry::where('source_type', 'input_vat_claim')->where('source_id', $expense->id)->posted()->whereNull('reverses_id')
            ->with(['lines.account', 'reversal'])->orderBy('id')->get()
            ->filter(fn (JournalEntry $e) => $e->lines->contains(fn ($l) => in_array($l->account->code, ['1300', '3900'], true) && Money::fils($l->debit) > 0));

        return $entries->filter(fn (JournalEntry $e) => $e->reversal === null
            || ($includeReversed && ! ($e->reversal->details['withdrawn'] ?? false)))->values();
    }

    private function move(CompanyExpense $expense, string $debit, string $credit, string $date, string $text): JournalEntry
    {
        $vat = $this->recoverable($expense);

        return $this->journals->postGala($date, 'VATR', $text, [
            J::dr($debit, $vat, ['tax_code' => 'P-SR', 'description' => "Input VAT {$expense->register_no}"]),
            J::cr($credit, $vat, ['tax_code' => 'P-SR', 'description' => "Input VAT {$expense->register_no}"]),
        ], ['source_type' => 'input_vat_claim', 'source_id' => $expense->id, 'details' => ['expense' => $expense->ref, 'register_no' => $expense->register_no, 'claim_period' => $expense->vat_claim_period]]);
    }

    /** The claim entry's date: the later of the claim period's first day and the posting date, on an open day. */
    private function claimDate(string $period, string $posting): string
    {
        $q = $this->vat->period($period);
        $date = max($q['from']->toDateString(), $posting);
        if (! $this->locks->isLocked($date)) {
            return $date;
        }
        $today = Dubai::today()->toDateString();
        if ($today <= $q['to']->toDateString() && ! $this->locks->isLocked($today)) {
            return $today;
        }

        throw ValidationException::withMessages(['claim' => "The months of {$period} are locked, so the VAT cannot be claimed there."]);
    }

    private function unlockedOr(string $date): string
    {
        return $this->locks->isLocked($date) ? Dubai::today()->toDateString() : $date;
    }

    private function openOrFail(string $date): string
    {
        if ($this->locks->isLocked($date)) {
            throw ValidationException::withMessages(['claim' => "The month of {$date} is locked, so the claim made there cannot be withdrawn. Unlock it first."]);
        }

        return $date;
    }
}
