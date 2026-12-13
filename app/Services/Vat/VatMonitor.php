<?php

namespace App\Services\Vat;

use App\Enums\BreakdownCode;
use App\Enums\DocumentType;
use App\Models\CompanyExpense;
use App\Models\Document;
use App\Models\Landlord;
use App\Models\VatReturn;
use App\Services\Settings;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * What needs attention on VAT today: return deadlines, and landlords who are not VAT-registered but
 * are getting close to the registration thresholds. Registering is the landlord's decision and action.
 */
class VatMonitor
{
    /** Days before the due date on which a reminder is shown. */
    public const REMIND_AT = [30, 14, 7, 3, 1];

    /** Guest invoice lines that would be taxable supplies if the landlord were registered. Government fees are not. */
    private const TAXABLE = [
        BreakdownCode::Accommodation, BreakdownCode::ExtraGuestFee, BreakdownCode::PetFee,
        BreakdownCode::OtherGuestFee, BreakdownCode::CleaningFee, BreakdownCode::Discount,
    ];

    public function __construct(private VatReturnBuilder $builder, private Settings $settings) {}

    /**
     * Every return that is not filed and paid: Gala Guests' own, and those of landlords Gala files for.
     *
     * @return list<array<string, mixed>>
     */
    public function deadlines(?CarbonImmutable $today = null): array
    {
        $today ??= Dubai::today();
        $rows = [];

        $first = collect([
            Document::whereIn('type', [DocumentType::TaxInvoiceFee, DocumentType::CreditNoteFee])->min('issue_date'),
            CompanyExpense::whereNotNull('posted_on')->min('posted_on'),
        ])->filter()->min();

        if ($first !== null) {
            $rows = $this->entityDeadlines(null, substr((string) $first, 0, 10), $today);
        }

        foreach (Landlord::where('vat_registered', true)->where('gala_files_return', true)->orderBy('code')->get() as $landlord) {
            $start = Document::tax()->where('landlord_id', $landlord->id)->min('issue_date');
            if ($start !== null) {
                $rows = array_merge($rows, $this->entityDeadlines($landlord, substr((string) $start, 0, 10), $today));
            }
        }

        usort($rows, fn ($a, $b) => [$a['due'], $a['entity']] <=> [$b['due'], $b['entity']]);

        return $rows;
    }

    /**
     * The deadlines to show today: on the 30th, 14th, 7th, 3rd and last day before the 28th, every day
     * once overdue, and a filed return that still has tax to pay.
     *
     * @return list<array<string, mixed>>
     */
    public function reminders(?CarbonImmutable $today = null): array
    {
        return array_values(array_filter($this->deadlines($today), fn (array $d) => $d['remind']));
    }

    /**
     * Landlords who are not VAT-registered, with their taxable supplies over the last 12 months and
     * expected over the next 30 days, against the registration thresholds.
     *
     * @return list<array<string, mixed>>
     */
    public function thresholds(?CarbonImmutable $today = null): array
    {
        $today ??= Dubai::today();
        $mandatory = Money::fils($this->settings->get('vat_threshold_mandatory'));
        $voluntary = Money::fils($this->settings->get('vat_threshold_voluntary'));
        $codes = array_map(fn (BreakdownCode $c) => $c->value, self::TAXABLE);
        $taxable = fn (Document $d) => $d->lines->whereIn('code', $codes)->sum(fn ($line) => Money::fils($line->net));

        $rows = [];
        $landlords = Landlord::where(fn ($w) => $w->where('vat_registered', false)->orWhereNull('vat_registered'))->orderBy('code')->get();

        foreach ($landlords as $landlord) {
            $issued = Document::whereIn('type', [DocumentType::TaxInvoiceGuest, DocumentType::CreditNoteGuest])->where('landlord_id', $landlord->id)
                ->whereDate('issue_date', '>', $today->subMonths(12)->toDateString())->whereDate('issue_date', '<=', $today->toDateString())->with('lines')->get();
            $rolling = $issued->sum(fn (Document $d) => ($d->type === DocumentType::CreditNoteGuest ? -1 : 1) * $taxable($d));

            // Bookings that will be invoiced in the next 30 days.
            $forward = Document::where('type', DocumentType::ProFormaGuest)->where('status', Document::CURRENT)->where('landlord_id', $landlord->id)
                ->whereDate('conversion_due_date', '>', $today->toDateString())->whereDate('conversion_due_date', '<=', $today->addDays(30)->toDateString())
                ->with('lines')->get()->sum($taxable);

            // The FTA's two tests: the last 12 months, and the next 30 days on their own.
            $measure = max($rolling, $forward);
            $level = match (true) {
                $measure >= $mandatory => 'mandatory_100',
                $measure * 100 >= $mandatory * 80 => 'mandatory_80',
                $measure >= $voluntary => 'voluntary_100',
                $measure * 100 >= $voluntary * 80 => 'voluntary_80',
                default => 'ok',
            };

            $rows[] = [
                'landlord_id' => $landlord->id, 'code' => $landlord->code, 'name' => $landlord->legal_name, 'confirmed' => $landlord->vat_registered === false,
                'rolling_12_months' => Money::decimal($rolling), 'next_30_days' => Money::decimal($forward),
                'percent_of_mandatory' => $mandatory > 0 ? round($measure / $mandatory * 100, 1) : 0.0,
                'percent_of_voluntary' => $voluntary > 0 ? round($measure / $voluntary * 100, 1) : 0.0,
                'level' => $level, 'alert' => $level !== 'ok',
                'message' => match ($level) {
                    'mandatory_100' => 'Over the mandatory registration threshold. The landlord has to register for VAT.',
                    'mandatory_80' => 'Within 20% of the mandatory registration threshold.',
                    'voluntary_100' => 'Over the voluntary registration threshold. The landlord may register.',
                    'voluntary_80' => 'Within 20% of the voluntary registration threshold.',
                    default => '',
                },
            ];
        }

        usort($rows, fn ($a, $b) => $b['percent_of_mandatory'] <=> $a['percent_of_mandatory']);

        return $rows;
    }

    public function thresholdAlerts(?CarbonImmutable $today = null): array
    {
        return array_values(array_filter($this->thresholds($today), fn (array $t) => $t['alert']));
    }

    private function entityDeadlines(?Landlord $landlord, string $firstActivity, CarbonImmutable $today): array
    {
        $records = VatReturn::where('entity_type', $landlord ? VatReturn::LANDLORD : VatReturn::GALA)->where('landlord_id', $landlord?->id)->get()->keyBy('period');
        $period = $this->builder->periodFor($firstActivity, $landlord);
        $current = $this->builder->periodFor($today, $landlord);
        $rows = [];

        for ($guard = 0; $guard < 200; $guard++) {
            $q = $this->builder->period($period, $landlord);
            $record = $records->get($period);
            $status = $record?->status ?? VatReturn::DRAFT;
            $days = (int) $today->diffInDays(CarbonImmutable::parse($q['due']->toDateString(), $today->timezone), false);
            $unpaid = $status === VatReturn::FILED && Money::fils($record->payable) > 0;
            $open = ! in_array($status, [VatReturn::FILED, VatReturn::PAID], true);

            if ($open || $unpaid) {
                $rows[] = [
                    'entity' => $landlord?->code ?? 'gala', 'entity_name' => $landlord?->legal_name ?? 'Gala Guests', 'landlord_id' => $landlord?->id,
                    'period' => $period, 'label' => $q['label'], 'due' => $q['due']->toDateString(), 'days_left' => $days, 'status' => $status,
                    'overdue' => $days < 0, 'unpaid' => $unpaid,
                    'remind' => $days <= 0 || in_array($days, self::REMIND_AT, true) || ($unpaid && $days <= 30),
                    'message' => match (true) {
                        $unpaid => "VAT return {$period} is filed but ".Money::format($record->payable).' is not recorded as paid. Payment is due by '.$q['due']->format('d M Y').'.',
                        $days < 0 => "VAT return {$period} was due on ".$q['due']->format('d M Y').' and is not filed.',
                        $days === 0 => "VAT return {$period} and its payment are due today.",
                        default => "VAT return {$period} and its payment are due in {$days} ".($days === 1 ? 'day' : 'days').', on '.$q['due']->format('d M Y').'.',
                    },
                ];
            }

            if ($period === $current) {
                break;
            }
            $period = $this->builder->periodFor($q['to']->addDay(), $landlord);
        }

        return $rows;
    }
}
