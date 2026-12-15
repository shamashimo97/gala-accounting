<?php

namespace App\Console\Commands;

use App\Enums\AuditSource;
use App\Models\BackfillRun;
use App\Services\Backfill\Backfill;
use App\Support\AuditContext;
use Illuminate\Console\Command;

class BackfillCommand extends Command
{
    protected $signature = 'gala:backfill
        {--from=2026-10-01 : First day}
        {--to= : Last day (default today)}
        {--commit : After a clean dry run, commit for real}';

    protected $description = 'Replay the books day by day from 2026-10-01: dry run by default, --commit to keep it';

    public function handle(Backfill $backfill, AuditContext $audit): int
    {
        @set_time_limit(0);
        $from = (string) $this->option('from');
        $to = $this->option('to') ?: null;

        return $audit->runAs(AuditSource::Console, function () use ($backfill, $from, $to) {
            $readiness = $backfill->readiness($from, $to);
            foreach ($readiness['blockers'] as $b) {
                $this->error('Blocker: '.$b);
            }
            foreach ($readiness['warnings'] as $w) {
                $this->warn('Warning: '.$w);
            }
            if (! $readiness['ok']) {
                return self::FAILURE;
            }

            $this->info("Dry run from {$readiness['resume_from']}…");
            $dry = $backfill->dryRun($from, $to);
            $this->summarise($dry);
            if (! $dry->passed() || ! $this->option('commit')) {
                return $dry->passed() ? self::SUCCESS : self::FAILURE;
            }

            $this->info('Committing…');
            $run = $backfill->commit($from, $to);
            $this->summarise($run);

            return $run->passed() ? self::SUCCESS : self::FAILURE;
        });
    }

    private function summarise(BackfillRun $run): void
    {
        $r = $run->report ?? [];
        $this->line(sprintf('%s %s: %s. %d day(s). Documents: %s. Journals: %s. Still blocked: %d. Mirror failures: %d.',
            $run->mode, $run->id, $run->status, $r['days'] ?? 0,
            json_encode($r['documents'] ?? []), json_encode($r['journals_by_stage'] ?? []),
            count($r['still_blocked'] ?? []), count($r['mirror_failures'] ?? [])));
        if ($run->error) {
            $this->error($run->error);
        }
    }
}
