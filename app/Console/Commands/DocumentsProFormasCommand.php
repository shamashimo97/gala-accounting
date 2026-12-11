<?php

namespace App\Console\Commands;

use App\Enums\AuditSource;
use App\Services\Documents\ProFormaService;
use App\Support\AuditContext;
use Illuminate\Console\Command;

class DocumentsProFormasCommand extends Command
{
    protected $signature = 'documents:proformas {--scheduled : Mark the run as started by the scheduler}';

    protected $description = 'Create, regenerate or void pro formas so they match the synced reservations';

    public function handle(ProFormaService $proFormas, AuditContext $audit): int
    {
        $counts = $audit->runAs($this->option('scheduled') ? AuditSource::Scheduler : AuditSource::Console, fn () => $proFormas->syncAll());

        ksort($counts);
        $this->info($counts === [] ? 'No reservations to look at.' : collect($counts)->map(fn ($n, $outcome) => "{$n} ".str_replace('_', ' ', $outcome))->implode(', ').'.');

        return self::SUCCESS;
    }
}
