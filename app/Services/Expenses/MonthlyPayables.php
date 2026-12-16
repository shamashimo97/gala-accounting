<?php

namespace App\Services\Expenses;

use App\Enums\DocumentType;
use App\Enums\ReservationStatus;
use App\Models\Company;
use App\Models\CompanyExpense;
use App\Models\Document;
use App\Models\ReferralAgent;
use App\Models\ReferralAgreement;
use App\Models\Reservation;
use App\Models\Supplier;
use App\Services\Documents\DocumentPdf;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Gala's own monthly payables that the app works out by itself (Owner, 2026-12-16, DECISIONS.md 13 and 14).
 *
 *  Referral commission: each agent earns their percent of the management fee base (the same base Gala's fee is
 *  charged on) on the properties they brought, out of Gala's fee. Counted on the fee tax invoices issued in the
 *  month, less fee credit notes. Booked to 6100 Referral Commissions, paid on the agent's pay day next month.
 *
 *  Cleaning: Gala keeps the cleaning fee guests pay and pays the cleaning company. That company does not issue
 *  invoices, so Gala issues a self-billed invoice on its behalf: the cleaning fees of the confirmed stays that
 *  checked out in the month, on mapped, invoiced listings. Booked to 6050 Cleaning.
 *
 * Each becomes a draft company expense with its statement PDF attached, ready to post. Running a month again
 * does nothing for a payee whose expense for that month already exists (and is not reversed).
 */
class MonthlyPayables
{
    public function __construct(private ExpenseService $expenses, private DocumentPdf $pdf) {}

    /** @return list<array{payee: string, kind: string, amount: string, expense: ?string, skipped: ?string}> */
    public function run(string $month): array
    {
        $start = $this->month($month);

        if ($start->endOfMonth()->greaterThanOrEqualTo(Dubai::today())) {
            throw new InvalidArgumentException("{$month} has not finished yet.");
        }

        $results = [];

        foreach (ReferralAgent::where('active', true)->with('supplier')->orderBy('id')->get() as $agent) {
            $results[] = $this->book('referral', $agent->supplier, $start, $this->referral($agent, $month), $agent->pay_day, $agent->vat_registered);
        }

        foreach (Supplier::where('self_billed_cleaning', true)->where('active', true)->orderBy('id')->get() as $supplier) {
            $results[] = $this->book('cleaning', $supplier, $start, $this->cleaning($month), 15, false);
        }

        return $results;
    }

    /** @return array{lines: list<array<string, mixed>>, total: int} the agent's commission for the month, in fils */
    public function referral(ReferralAgent $agent, string $month): array
    {
        $start = $this->month($month);
        [$from, $to] = [$start->toDateString(), $start->endOfMonth()->toDateString()];
        $lines = [];

        $agreements = ReferralAgreement::where('referral_agent_id', $agent->id)->with('property')
            ->whereDate('valid_from', '<=', $to)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $from))
            ->get();

        foreach ($agreements as $agreement) {
            $documents = Document::whereIn('type', [DocumentType::TaxInvoiceFee, DocumentType::CreditNoteFee])
                ->where('property_id', $agreement->property_id)
                ->whereDate('issue_date', '>=', max($from, $agreement->valid_from->toDateString()))
                ->whereDate('issue_date', '<=', min($to, $agreement->valid_to?->toDateString() ?? $to))
                ->orderBy('issue_date')->orderBy('id')->get();

            foreach ($documents as $document) {
                $sign = $document->type === DocumentType::CreditNoteFee ? -1 : 1;
                $base = $sign * Money::fils($document->data()['fee']['fee_base'] ?? 0);

                $lines[] = [
                    'date' => $document->issue_date->format('d M Y'),
                    'reference' => $document->serial,
                    'property' => $agreement->property->official_name,
                    'base' => $base,
                    'percent' => $agreement->percent,
                    'amount' => Money::ratio($base, Money::basisPoints($agreement->percent), 10000),
                ];
            }
        }

        return ['lines' => $lines, 'total' => array_sum(array_column($lines, 'amount'))];
    }

    /** @return array{lines: list<array<string, mixed>>, total: int} cleaning fees of the month's check-outs, in fils */
    public function cleaning(string $month): array
    {
        $start = $this->month($month);
        $lines = [];

        Reservation::where('status', ReservationStatus::Confirmed)
            ->whereBetween('check_out', [$start->toDateString(), $start->endOfMonth()->toDateString()])
            ->whereHas('listing', fn ($q) => $q->whereNotNull('property_id')->where('internal_only', false))
            ->with(['listing.property', 'lines' => fn ($q) => $q->where('code', 'cleaning_fee')])
            ->orderBy('check_out')->orderBy('id')
            ->each(function (Reservation $reservation) use (&$lines) {
                $fee = $reservation->lines->sum(fn ($line) => Money::fils($line->amount));

                if ($fee !== 0) {
                    $lines[] = [
                        'date' => $reservation->check_out->format('d M Y'),
                        'reference' => (string) $reservation->hostaway_reservation_id,
                        'property' => $reservation->listing->property->official_name,
                        'amount' => $fee,
                    ];
                }
            });

        return ['lines' => $lines, 'total' => array_sum(array_column($lines, 'amount'))];
    }

    // ------------------------------------------------------------------------------------------

    private function book(string $kind, Supplier $supplier, CarbonImmutable $start, array $calc, int $payDay, bool $vatRegistered): array
    {
        $month = $start->format('Y-m');
        $invoiceNo = ($kind === 'referral' ? 'COMM-' : 'SBI-CLEAN-').$month;
        $result = ['payee' => $supplier->name, 'kind' => $kind, 'amount' => Money::decimal($calc['total']), 'expense' => null, 'skipped' => null];

        $existing = CompanyExpense::where('supplier_id', $supplier->id)->where('invoice_key', strtoupper(str_replace('-', '', $invoiceNo)))
            ->where('status', '!=', CompanyExpense::REVERSED)->first();

        if ($existing) {
            return ['expense' => $existing->ref, 'skipped' => 'already booked'] + $result;
        }
        if ($calc['total'] <= 0) {
            return ['skipped' => 'nothing due'] + $result;
        }
        if ($vatRegistered) {
            // A VAT-registered agent must send their own tax invoice; nothing is self-billed for them.
            return ['skipped' => 'VAT-registered agent: book their tax invoice'] + $result;
        }

        $payBy = $start->addMonthNoOverflow()->day(min($payDay, 28));
        $title = $kind === 'referral' ? 'Referral commission statement' : 'Self-billed invoice (issued by the recipient on the supplier\'s behalf)';
        $description = $kind === 'referral'
            ? "Referral commission, {$start->format('F Y')}"
            : "Cleaning services, {$start->format('F Y')} (self-billed)";

        $html = view('payables.statement', [
            'title' => $title, 'number' => $invoiceNo, 'kind' => $kind, 'supplier' => $supplier,
            'company' => Company::current(), 'period' => $start->format('F Y'),
            'date' => $start->endOfMonth()->format('d M Y'), 'payBy' => $payBy->format('d M Y'),
            'lines' => $calc['lines'], 'total' => $calc['total'],
        ])->render();

        $dir = storage_path('app/tmp');
        File::ensureDirectoryExists($dir);
        $path = $dir.'/'.$invoiceNo.'-'.$supplier->id.'.pdf';
        File::put($path, $this->pdf->renderHtml($html));

        try {
            $expense = $this->expenses->saveDraft([
                'supplier_id' => $supplier->id,
                'supplier_invoice_no' => $invoiceNo,
                'invoice_date' => $start->endOfMonth()->toDateString(),
                'cost_centre' => $kind === 'referral' ? 'Operations' : 'Cleaning',
                'notes' => "Worked out automatically from the {$start->format('F Y')} ".($kind === 'referral' ? 'fee invoices' : 'check-outs').'. Pay by '.$payBy->format('d M Y').'. Check the attached statement, then post.',
                'lines' => [[
                    'description' => $description,
                    'account' => $kind === 'referral' ? '6100' : '6050',
                    'vat_treatment' => 'out_of_scope',
                    'net' => Money::decimal($calc['total']),
                ]],
            ], null, new UploadedFile($path, basename($path), 'application/pdf', null, true));
        } finally {
            File::delete($path);
        }

        return ['expense' => $expense->ref] + $result;
    }

    private function month(string $month): CarbonImmutable
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new InvalidArgumentException('Give the month as YYYY-MM.');
        }

        return CarbonImmutable::parse($month.'-01', config('gala.timezone'))->startOfDay();
    }

    /** The previous calendar month, YYYY-MM. */
    public static function lastMonth(): string
    {
        return Dubai::today()->startOfMonth()->subMonthNoOverflow()->format('Y-m');
    }
}
