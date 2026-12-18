<?php

namespace App\Services\Reconciliation;

use App\Enums\ReservationStatus;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Channel;
use App\Models\ChannelPayoutLine;
use App\Models\JournalEntry;
use App\Models\Reservation;
use App\Models\ReservationLine;
use App\Services\Settings;
use App\Support\Dubai;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * Each reservation's payout side by side: what Hostaway says the channel owes, what the channel's own
 * statement says it paid, and why the two differ.
 *
 * Booking.com (and any channel that does the same) charges 5% VAT on its commission and payment fee and
 * takes it out of the payout. Hostaway's breakdown has no field for it, so a payout short by exactly that
 * VAT is explained, not short.
 */
class PayoutComparison
{
    public const TIES = 'ties';
    public const CHANNEL_VAT = 'channel_vat';
    public const SHORT = 'short';
    public const OVER = 'over';
    public const NOT_PAID = 'not_paid';
    public const NOT_DUE = 'not_due';

    public const LABELS = [
        self::TIES => 'Ties',
        self::CHANNEL_VAT => 'Short by the channel\'s VAT on its fees',
        self::SHORT => 'Short',
        self::OVER => 'Paid more',
        self::NOT_PAID => 'Not paid yet',
        self::NOT_DUE => 'Not due yet',
    ];

    public function __construct(private Settings $settings) {}

    /** The channel's VAT on what it keeps (commission, payment fee, resolutions), in fils: 5% of the OTA deductions. */
    public function channelVat(Reservation $reservation): int
    {
        // Since 18 Dec 2026 Booking.com's fee VAT is a derived line in the breakdown, so the expected payout
        // already has it taken off: nothing left to explain.
        if ($reservation->lines->contains(fn (ReservationLine $l) => str_starts_with((string) $l->source_name, 'derived:'))) {
            return 0;
        }

        $deductions = $reservation->lines->filter(fn (ReservationLine $l) => $l->code->isOtaDeduction())->sum(fn (ReservationLine $l) => Money::fils($l->amount));

        return (int) round(abs($deductions) * (float) $this->settings->get('vat_rate') / 100);
    }

    /**
     * @param  array{channel_id?: int|string|null, status?: string|null}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(array $filters = []): Collection
    {
        $receivable = Account::of(Account::GALA, '1100')->id;
        $tolerance = Money::fils($this->settings->get('payout_tolerance'));
        $today = Dubai::today()->toDateString();
        $start = BankAccount::where('active', true)->whereNotNull('opening_date')->min('opening_date');

        $supply = JournalEntry::standing()->posted()->where('book', Account::GALA)->where('stage', 'S2')->whereNotNull('reservation_id')->with('lines')->get()
            ->mapWithKeys(fn (JournalEntry $e) => [$e->reservation_id => (int) $e->lines->where('account_id', $receivable)->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit))]);
        $lines = ChannelPayoutLine::whereNotNull('reservation_id')->get()->groupBy('reservation_id');

        $reservations = Reservation::where('status', ReservationStatus::Confirmed)
            ->where(fn ($q) => $q->whereIn('id', $supply->keys())->orWhereIn('id', $lines->keys()))
            ->when($start, fn ($q) => $q->whereDate('check_out', '>=', $start))
            ->when($filters['channel_id'] ?? null, fn ($q, $id) => $q->where('channel_id', $id))
            ->with(['channel', 'lines', 'listing'])->orderBy('check_in')->get();

        return $reservations->map(function (Reservation $r) use ($supply, $lines, $tolerance, $today) {
            $expected = (int) ($supply[$r->id] ?? 0);
            $vat = $this->channelVat($r);
            $own = $lines->get($r->id, collect());
            $received = (int) $own->sum(fn (ChannelPayoutLine $l) => Money::fils($l->amount));
            $due = Channel::payoutDueFor($r->channel, $r->check_in, $r->check_out)->toDateString();

            $status = match (true) {
                $own->isEmpty() => $today > $due ? self::NOT_PAID : self::NOT_DUE,
                abs($received - $expected) <= $tolerance => self::TIES,
                $vat > 0 && abs($expected - $vat - $received) <= $tolerance => self::CHANNEL_VAT,
                $received < $expected => self::SHORT,
                default => self::OVER,
            };

            return [
                'reservation' => $r,
                'channel' => $r->channel?->name ?? '—',
                'code' => $r->channel_confirmation_code,
                'expected' => $expected,
                'channel_vat' => $vat,
                'received' => $own->isEmpty() ? null : $received,
                'difference' => $own->isEmpty() ? null : $received - $expected,
                'unexplained' => $own->isEmpty() ? null : ($status === self::CHANNEL_VAT ? 0 : $received - $expected),
                'paid_on' => $own->min('payout_date')?->format('Y-m-d'),
                'payouts' => $own->pluck('payout_reference')->filter()->unique()->values()->all(),
                'due' => $due,
                'status' => $status,
            ];
        })->when($filters['status'] ?? null, fn ($rows, $s) => $rows->where('status', $s))->values();
    }
}
