<?php

namespace App\Console\Commands;

use App\Services\Hostaway\HostawayClient;
use App\Services\Hostaway\HostawaySync;
use Illuminate\Console\Command;
use Throwable;

class HostawaySyncCommand extends Command
{
    protected $signature = 'hostaway:sync
        {--from= : First check-in date (Y-m-d). Default: today minus 120 days}
        {--to= : Last check-in date (Y-m-d). Default: today plus 365 days}
        {--reservation= : Sync one Hostaway reservation ID only}
        {--listings : Sync listings only}
        {--test : Only test the connection}
        {--scheduled : Mark the run as started by the scheduler}';

    protected $description = 'Pull listings and reservations from Hostaway, store snapshots and re-derive breakdowns';

    public function handle(HostawaySync $sync, HostawayClient $client): int
    {
        foreach (['from', 'to'] as $option) {
            if ($this->option($option) && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->option($option))) {
                $this->error("--{$option} must be a date like 2026-10-01.");

                return self::INVALID;
            }
        }

        $source = $this->option('scheduled') ? 'scheduler' : 'console';

        try {
            if ($this->option('test')) {
                $this->info('Connected. Hostaway reports '.$client->testConnection()['listings'].' listing(s).');

                return self::SUCCESS;
            }

            $run = match (true) {
                (bool) $this->option('reservation') => $sync->reservation((int) $this->option('reservation'), $source),
                (bool) $this->option('listings') => $sync->listingsOnly($source),
                default => $sync->window($this->option('from'), $this->option('to'), $source),
            };
        } catch (Throwable $e) {
            $this->error('Sync failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Sync run {$run->id} completed.");
        $this->table(['Count', 'Value'], collect($run->counts)->map(fn ($v, $k) => [$k, $v])->values()->all());

        return self::SUCCESS;
    }
}
