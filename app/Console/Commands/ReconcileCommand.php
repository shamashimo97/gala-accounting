<?php

namespace App\Console\Commands;

use App\Enums\AuditSource;
use App\Services\Reconciliation\ReconciliationRunner;
use App\Support\AuditContext;
use Illuminate\Console\Command;

class ReconcileCommand extends Command
{
    protected $signature = 'reconcile:run {--scheduled : Run as the scheduler}';

    protected $description = 'Run the eight reconciliation checks and raise or clear discrepancies';

    public function handle(ReconciliationRunner $runner, AuditContext $audit): int
    {
        $run = $audit->runAs($this->option('scheduled') ? AuditSource::Scheduler : AuditSource::Console, fn () => $runner->run());

        $this->table(['Check', 'Result', 'Checked', 'Open'], array_map(fn ($r) => [
            $r['label'], ['ok' => 'OK', 'problems' => 'PROBLEMS', 'error' => 'COULD NOT RUN'][$r['status']], $r['checked'].(isset($r['note']) ? " ({$r['note']})" : ''), $r['open'],
        ], $run->results));
        $this->line("{$run->raised} raised, {$run->cleared} cleared, {$run->active_after} open in total.");

        // A check that could not run is a failure of the job; discrepancies found are its normal output.
        return collect($run->results)->contains(fn ($r) => $r['status'] === 'error') ? self::FAILURE : self::SUCCESS;
    }
}
