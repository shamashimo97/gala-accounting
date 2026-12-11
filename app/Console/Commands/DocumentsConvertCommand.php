<?php

namespace App\Console\Commands;

use App\Enums\AuditSource;
use App\Services\Documents\ConversionService;
use App\Support\AuditContext;
use Illuminate\Console\Command;

class DocumentsConvertCommand extends Command
{
    protected $signature = 'documents:convert
        {--as-of= : Backfill only: treat this date (Y-m-d) as today when deciding what is due}
        {--backdate : Backfill only: date each invoice at its conversion date instead of today}
        {--dry-run : Report what would be converted or blocked; issue nothing}
        {--reservation= : Only this internal reservation id}
        {--scheduled : Mark the run as started by the scheduler}';

    protected $description = 'Convert due pro formas into tax invoices, in serial order';

    public function handle(ConversionService $conversion, AuditContext $audit): int
    {
        $asOf = $this->option('as-of');

        if ($asOf !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf)) {
            $this->error('--as-of must be a date like 2026-10-19.');

            return self::INVALID;
        }
        if ($asOf !== null && ! $this->option('backdate') && ! $this->option('dry-run')) {
            $this->error('--as-of changes invoice dates, so it is only allowed with --backdate (backfill) or --dry-run.');

            return self::INVALID;
        }

        $source = $this->option('scheduled') ? AuditSource::Scheduler : AuditSource::Console;
        $only = $this->option('reservation') !== null ? (int) $this->option('reservation') : null;

        $report = $audit->runAs($source, fn () => $conversion->run($asOf, (bool) $this->option('backdate'), (bool) $this->option('dry-run'), $source->value, $only));

        foreach ($report['converted'] as $row) {
            $this->line(sprintf('%s  reservation %s  %s  %s', $row['outcome'] === 'ready' ? 'READY    ' : 'CONVERTED', $row['hostaway_reservation_id'], $row['guest_serial'] ?? '', $row['fee_serial'] ?? ''));
        }
        foreach ($report['blocked'] as $row) {
            $this->warn(sprintf('BLOCKED    reservation %s  %s', $row['hostaway_reservation_id'], implode('; ', $row['reasons'])));
        }

        $this->info(sprintf('%s%d converted, %d blocked (as of %s).', $report['dry_run'] ? 'Dry run: ' : '', count($report['converted']), count($report['blocked']), $report['as_of']));

        return self::SUCCESS;
    }
}
