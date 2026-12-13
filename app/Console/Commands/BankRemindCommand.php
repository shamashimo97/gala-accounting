<?php

namespace App\Console\Commands;

use App\Enums\AuditSource;
use App\Enums\Role;
use App\Mail\BankCycleReminderMail;
use App\Models\AuditLog;
use App\Models\BankCycle;
use App\Models\User;
use App\Services\Bank\BankCycles;
use App\Services\Settings;
use App\Support\AuditContext;
use App\Support\Dubai;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Reminds the accountants to upload a bank statement: once on the day a cycle ends, and once more when it
 * becomes overdue. The Today tile shows the same cycles all along.
 */
class BankRemindCommand extends Command
{
    protected $signature = 'bank:remind {--scheduled : Run as the scheduler}';

    protected $description = 'Email a reminder for bank cycles that end today or have become overdue';

    public function handle(BankCycles $cycles, Settings $settings, AuditContext $audit): int
    {
        $cycles->ensureAll();
        $today = Dubai::today();
        $grace = (int) $settings->get('bank_upload_grace_days');

        $due = BankCycle::whereNull('uploaded_at')->where('status', BankCycle::AWAITING)->whereDate('to_date', '<=', $today->toDateString())
            ->whereHas('account', fn ($q) => $q->where('active', true))->with('account')->orderBy('to_date')->get()
            ->map(function (BankCycle $cycle) use ($today, $grace) {
                // Calendar days, both sides as plain dates: the cycle's dates carry no time zone.
                $late = (int) CarbonImmutable::parse($cycle->to_date->toDateString())->diffInDays(CarbonImmutable::parse($today->toDateString()));
                $cycle->days_late = $late;
                $cycle->overdue = $late > $grace;
                // Once on the end date (or the first run after it), once when it turns overdue.
                $cycle->remind = $cycle->reminded_at === null || ($cycle->overdue && Dubai::format($cycle->reminded_at, 'Y-m-d') <= CarbonImmutable::parse($cycle->to_date->toDateString())->addDays($grace)->toDateString());

                return $cycle;
            })->where('remind', true)->values();

        if ($due->isEmpty()) {
            $this->line('No bank statement reminder is due.');

            return self::SUCCESS;
        }

        $to = User::where('is_active', true)->whereIn('role', [Role::SuperAdmin->value, Role::Accountant->value])->pluck('email')->all();
        $rows = $due->map(fn (BankCycle $c) => ['account' => $c->account->name, 'cycle' => $c->label(), 'dates' => $c->from_date->format('d M').' – '.$c->to_date->format('d M Y'), 'overdue' => $c->overdue, 'days_late' => $c->days_late]);

        $audit->runAs($this->option('scheduled') ? AuditSource::Scheduler : AuditSource::Console, function () use ($to, $rows, $due) {
            if ($to !== []) {
                Mail::to($to)->send(new BankCycleReminderMail($rows));
            }
            BankCycle::whereIn('id', $due->pluck('id'))->update(['reminded_at' => now()]);
            AuditLog::record('bank_cycle.reminded', null, [], ['cycles' => $rows->map(fn ($r) => "{$r['account']} {$r['cycle']}")->all(), 'recipients' => count($to)]);
        });

        $this->line($due->count().' '.str('cycle')->plural($due->count()).' reminded to '.count($to).' '.str('person')->plural(count($to)).'.');

        return self::SUCCESS;
    }
}
