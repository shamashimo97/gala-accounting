<?php

namespace App\Services\Backfill;

use App\Mcp\Sandbox;
use App\Models\BackfillRun;
use App\Models\BankAccount;
use App\Models\Channel;
use App\Models\Document;
use App\Models\FeeAgreement;
use App\Models\HostawayListing;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\PeriodLock;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Documents\ConversionService;
use App\Services\Documents\ProFormaService;
use App\Services\Ledger\LedgerReports;
use App\Support\AuditContext;
use App\Support\Dubai;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Phase 9: replay the books from 2026-10-01 to today, one day at a time, as if the system had been live.
 * Each day runs what the nightly jobs run (pro formas at 02:30, conversion at 03:00, ledger catch-up),
 * with that day as the business date, so every stage is posted on its own date (Follow-up 4 §6).
 * A dry run does all of it inside a rolled-back transaction and reports what would happen, including the
 * mirror check for every landlord on every day. A commit does the same for real, one day per transaction,
 * and can be resumed.
 */
class Backfill
{
    public const START = '2026-10-01';

    /** A commit needs a clean dry run of the same range, this recent. */
    public const DRY_RUN_VALID_MINUTES = 120;

    public function __construct(
        private ProFormaService $proFormas,
        private ConversionService $conversion,
        private LedgerReports $reports,
        private Sandbox $sandbox,
    ) {}

    /**
     * What stops the backfill (blockers) and what it will run into (warnings), before anything runs.
     *
     * @return array{ok: bool, resume_from: string, blockers: list<string>, warnings: list<string>, counts: array<string, int>}
     */
    public function readiness(string $from = self::START, ?string $to = null): array
    {
        $to ??= Dubai::today()->toDateString();
        $resume = $this->resumeFrom($from);
        $blockers = [];
        $warnings = [];

        if ($from < self::START) {
            $blockers[] = 'The books start on '.self::START.'; the backfill cannot begin earlier.';
        }
        if ($to < $from || $to > Dubai::today()->toDateString()) {
            $blockers[] = 'The range must end on or before today and not before it starts.';
        }

        $reservations = Reservation::whereDate('check_out', '>=', $from)->count();
        if ($reservations === 0) {
            $blockers[] = 'No reservations from '.$from.' have been synced from Hostaway. Run the Hostaway sync from '.$from.' first.';
        }

        // Something issued outside the backfill after it would have to start: the serial order would break.
        $lastIssued = Document::tax()->max('issue_date');
        if ($lastIssued !== null && substr((string) $lastIssued, 0, 10) >= $resume) {
            $blockers[] = 'Tax documents were already issued up to '.substr((string) $lastIssued, 0, 10).', after the day the backfill would start ('.$resume.'). '
                .'The backfill must run before live invoicing starts.';
        }

        $locked = PeriodLock::active()->where('period', '>=', substr($resume, 0, 7))->where('period', '<=', substr($to, 0, 7))->pluck('period')->unique()->values();
        if ($locked->isNotEmpty()) {
            $blockers[] = 'These months are locked: '.$locked->implode(', ').'. Entries would be moved out of them.';
        }

        $frozen = Landlord::all()->reject(fn (Landlord $l) => $this->reports->mirror($l)['ok'])->pluck('code');
        if ($frozen->isNotEmpty()) {
            $blockers[] = 'Client money does not mirror the landlord ledger for: '.$frozen->implode(', ').'.';
        }

        $unmapped = HostawayListing::whereNull('property_id')->where('internal_only', false)
            ->whereIn('hostaway_listing_id', Reservation::whereDate('check_out', '>=', $from)->select('hostaway_listing_id'))->count();
        if ($unmapped > 0) {
            $warnings[] = "{$unmapped} listing(s) with bookings are not mapped to a property: their bookings stay blocked.";
        }

        $unconfirmed = FeeAgreement::whereNull('confirmed_at')->count();
        if ($unconfirmed > 0) {
            $warnings[] = "{$unconfirmed} fee agreement(s) are not confirmed: bookings that need them stay blocked until they are.";
        }

        $undecided = Channel::where('commission_vat_treatment', 'undecided')->pluck('name');
        if ($undecided->isNotEmpty()) {
            $warnings[] = 'OTA commission VAT is not set for: '.$undecided->implode(', ').'. The VAT return will keep warning about it.';
        }

        $banks = BankAccount::where('active', true)->get();
        if ($banks->isEmpty()) {
            $warnings[] = 'No bank accounts yet. Add them with their opening balance at '.$from.', then upload October to December statements cycle by cycle.';
        } elseif ($late = $banks->filter(fn (BankAccount $b) => $b->opening_date === null || $b->opening_date->toDateString() > $from)->pluck('name')->implode(', ')) {
            $warnings[] = "Opening balance is not dated {$from} for: {$late}.";
        }

        return [
            'ok' => $blockers === [],
            'resume_from' => $resume,
            'blockers' => $blockers,
            'warnings' => $warnings,
            'counts' => ['reservations' => $reservations, 'landlords' => Landlord::count(), 'tax_documents' => Document::tax()->count()],
        ];
    }

    /** The first day still to do: the day after the last committed day, or $from. */
    public function resumeFrom(string $from = self::START): string
    {
        $last = BackfillRun::where('mode', BackfillRun::COMMIT)->whereNotNull('last_day')->max('last_day');

        return $last ? max($from, CarbonImmutable::parse(substr((string) $last, 0, 10))->addDay()->toDateString()) : $from;
    }

    /** Replay the range inside a rolled-back transaction and keep the report. Nothing else is kept. */
    public function dryRun(string $from = self::START, ?string $to = null, ?User $by = null): BackfillRun
    {
        $to ??= Dubai::today()->toDateString();
        $run = $this->start(BackfillRun::DRY_RUN, $from, $to, $by);
        $readiness = $this->readiness($from, $to);

        if (! $readiness['ok']) {
            return $this->finish($run, 'refused', ['ok' => false, 'readiness' => $readiness]);
        }

        try {
            $report = $this->sandbox->run(fn () => $this->replay($readiness['resume_from'], $to));
        } catch (Throwable $e) {
            return $this->finish($run, 'failed', ['ok' => false, 'readiness' => $readiness], $e->getMessage());
        }

        return $this->finish($run, 'completed', $report + ['readiness' => $readiness]);
    }

    /**
     * Commit the range for real, one day per transaction. Needs a clean dry run of the same range from the
     * last two hours. Stops at the first day whose mirror check fails; that day is not kept.
     */
    public function commit(string $from = self::START, ?string $to = null, ?User $by = null): BackfillRun
    {
        $to ??= Dubai::today()->toDateString();
        $readiness = $this->readiness($from, $to);
        if (! $readiness['ok']) {
            throw ValidationException::withMessages(['backfill' => implode(' ', $readiness['blockers'])]);
        }

        $dry = BackfillRun::where('mode', BackfillRun::DRY_RUN)->whereDate('from', $from)->whereDate('to', $to)
            ->where('started_at', '>=', now()->subMinutes(self::DRY_RUN_VALID_MINUTES))->latest('id')->first();
        if (! $dry || ! $dry->passed()) {
            throw ValidationException::withMessages(['backfill' => 'Run a dry run of the same range first; it must pass (mirror check on every day) and be less than two hours old.']);
        }

        $run = $this->start(BackfillRun::COMMIT, $from, $to, $by);

        try {
            $report = $this->replay($readiness['resume_from'], $to, function (string $day, bool $ok) use ($run) {
                if ($ok) {
                    $run->update(['last_day' => $day]);
                }
            }, perDay: true);
        } catch (Throwable $e) {
            return $this->finish($run, 'failed', ['ok' => false, 'readiness' => $readiness], $e->getMessage());
        }

        return $this->finish($run, $report['ok'] ? 'completed' : 'failed', $report + ['readiness' => $readiness]);
    }

    /**
     * @param  callable(string, bool): void|null  $afterDay
     * @return array<string, mixed>
     */
    private function replay(string $from, string $to, ?callable $afterDay = null, bool $perDay = false): array
    {
        $journalsBefore = JournalEntry::max('id') ?? 0;
        $documentsBefore = Document::max('id') ?? 0;
        $landlords = Landlord::orderBy('code')->get();
        $days = [];
        $mirror = [];
        $blocked = [];

        for ($day = CarbonImmutable::parse($from); $day->toDateString() <= $to; $day = $day->addDay()) {
            $date = $day->toDateString();

            $work = fn () => Dubai::replay($date, function () use ($date, $landlords) {
                $pf = $this->proFormasFor($date);
                $conversion = $this->conversion->run($date, source: 'backfill');
                $failing = $landlords->reject(fn (Landlord $l) => $this->reports->mirror($l, $date)['ok'])->pluck('code')->all();

                return [$pf, $conversion, $failing];
            });

            if ($perDay) {
                try {
                    [$pf, $conversion, $failing] = DB::transaction(function () use ($work) {
                        $result = $work();
                        if ($result[2] !== []) {
                            throw new BackfillDayFailed($result); // rolls this day back
                        }

                        return $result;
                    });
                } catch (BackfillDayFailed $failed) {
                    [$pf, $conversion, $failing] = $failed->result;
                    $pf = ['rolled_back' => 1];
                }
            } else {
                [$pf, $conversion, $failing] = $work();
            }

            $days[$date] = ['pro_formas' => $pf, 'converted' => count($conversion['converted']), 'blocked' => count($conversion['blocked'])];
            foreach ($conversion['blocked'] as $row) {
                $blocked[$row['reservation_id']] = $row + ['day' => $date];
            }
            if ($failing !== []) {
                $mirror[$date] = $failing;
            }
            $afterDay && $afterDay($date, $failing === []);
            if ($failing !== [] && $perDay) {
                break;
            }
        }

        // Still blocked at the end of the range (a later day may have converted it).
        $stillBlocked = collect($blocked)->filter(fn ($row) => ! Document::where('reservation_id', $row['reservation_id'])->liveInvoices()->exists())->values();

        $journals = JournalEntry::where('id', '>', $journalsBefore);
        $documents = Document::where('id', '>', $documentsBefore);

        return [
            'ok' => $mirror === [],
            'from' => $from,
            'to' => $to,
            'days' => count($days),
            'documents' => (clone $documents)->selectRaw('type, COUNT(*) AS n')->groupBy('type')->pluck('n', 'type')->map(fn ($n) => (int) $n)->all(),
            'invoices_by_month' => (clone $documents)->tax()->get(['issue_date'])->groupBy(fn (Document $d) => $d->issue_date->format('Y-m'))->map->count()->all(),
            'journals_by_stage' => (clone $journals)->selectRaw('stage, COUNT(*) AS n')->groupBy('stage')->orderBy('stage')->pluck('n', 'stage')->map(fn ($n) => (int) $n)->all(),
            'out_of_date_entries' => (clone $journals)->whereDate('entry_date', '>', $to)->count(),
            'mirror_failures' => $mirror,
            'still_blocked' => $stillBlocked->map(fn ($r) => array_intersect_key($r, array_flip(['reservation_id', 'hostaway_reservation_id', 'due', 'reasons'])))->all(),
            'blocked_reasons' => $stillBlocked->flatMap(fn ($r) => $r['reasons'] ?? [])->countBy()->sortDesc()->all(),
            'per_day' => $days,
        ];
    }

    /** The 02:30 job as it would have run on $date: bookings known by then, not yet invoiced. */
    private function proFormasFor(string $date): array
    {
        $end = CarbonImmutable::parse($date, config('gala.timezone'))->endOfDay()->utc();
        $counts = [];

        Reservation::invoiceable()->whereIn('status', ['confirmed', 'cancelled'])
            ->where(fn ($q) => $q->whereNull('booked_at')->orWhere('booked_at', '<=', $end))
            ->whereNotIn('id', Document::query()->select('reservation_id')->whereNotNull('reservation_id')->where(fn ($q) => $q->liveInvoices()))
            ->orderBy('check_in')->orderBy('hostaway_reservation_id')
            ->each(function (Reservation $reservation) use (&$counts) {
                $outcome = $this->proFormas->sync($reservation);
                $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            });

        ksort($counts);

        return $counts;
    }

    private function start(string $mode, string $from, string $to, ?User $by): BackfillRun
    {
        return BackfillRun::create(['mode' => $mode, 'from' => $from, 'to' => $to, 'status' => 'running',
            'source' => app(AuditContext::class)->source()->value, 'started_by' => $by?->id, 'started_at' => now()]);
    }

    private function finish(BackfillRun $run, string $status, array $report, ?string $error = null): BackfillRun
    {
        $run->update(['status' => $status, 'report' => $report, 'error' => $error ? mb_substr($error, 0, 2000) : null, 'finished_at' => now()]);

        return $run;
    }
}
