<?php

namespace App\Console\Commands;

use App\Enums\AuditSource;
use App\Models\Property;
use App\Services\Statements\PropertyStatementService;
use App\Support\AuditContext;
use App\Support\Dubai;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

class PropertyStatementsCommand extends Command
{
    protected $signature = 'statements:properties
        {--month= : YYYY-MM, default last month}
        {--from= : First month of a backfill, YYYY-MM}
        {--to= : Last month of a backfill, YYYY-MM (default last month)}
        {--property= : One property id}
        {--no-pull : Do not re-pull Hostaway first}
        {--scheduled : Run as the scheduler}';

    protected $description = 'Generate the monthly owner statement for each property: re-pull Hostaway, compare with the books, finalise when clean';

    public function handle(PropertyStatementService $statements, AuditContext $audit): int
    {
        $last = Dubai::today()->subMonthNoOverflow()->format('Y-m');
        $months = $this->option('from')
            ? $this->months($this->option('from'), $this->option('to') ?: $last)
            : [$this->option('month') ?: $last];
        $source = $this->option('scheduled') ? 'scheduler' : ($this->option('from') ? 'backfill' : 'console');
        $failed = 0;

        foreach ($months as $period) {
            $properties = $this->option('property') ? Property::whereKey($this->option('property'))->get() : $statements->propertiesFor($period);
            $rows = [];

            foreach ($properties as $property) {
                try {
                    $statement = $audit->runAs($this->option('scheduled') ? AuditSource::Scheduler : AuditSource::Console,
                        fn () => $statements->generate($property, $period, $source, null, ! $this->option('no-pull')));
                    $rows[] = [$statement->number, $property->official_name, $statement->status, $statement->owner_share, $statement->future_owner_share, $statement->differences,
                        $statement->reconciliation['pull_error'] ?? ''];
                } catch (Throwable $e) {
                    $failed++;
                    $rows[] = ['—', $property->official_name, 'failed', '', '', '', mb_substr($e->getMessage(), 0, 120)];
                }
            }

            $this->info("{$period}: ".count($rows).' properties');
            $this->table(['Statement', 'Property', 'Status', 'Owner share', 'Still to come', 'Differences', 'Note'], $rows);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function months(string $from, string $to): array
    {
        $months = [];
        for ($m = CarbonImmutable::parse($from.'-01'); $m->format('Y-m') <= $to; $m = $m->addMonth()) {
            $months[] = $m->format('Y-m');
        }

        return $months;
    }
}
