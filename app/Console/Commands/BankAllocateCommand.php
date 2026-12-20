<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\BankLine;
use App\Models\User;
use App\Services\Bank\BankMatching;
use App\Services\Bank\ReservationAllocator;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Allocate bank credits to reservations from the command line.
 *
 *   bank:allocate --rank=335            the reservations line 335 could be for, best first
 *   bank:allocate --auto [--dry-run]    every open credit whose guest and amount point at one reservation
 *   bank:allocate --plan=/tmp/plan.json [--dry-run]
 *
 * A plan is a JSON list of steps, each one of:
 *   {"line": 335, "reservations": [503], "note": "..."}         allocate to these expected movements (reservations)
 *   {"line": 19, "transfer_account": 4}                           a transfer from / to another of our accounts
 *   {"line": 2, "explain": {"category": "other", "gl_account": "6010", "note": "..."}}
 */
class BankAllocateCommand extends Command
{
    protected $signature = 'bank:allocate {--rank= : Show the ranked reservations for one bank line} {--auto : Allocate every clear guest payment}
        {--plan= : A JSON plan file} {--dry-run : Check everything, post nothing} {--user= : Email of the user the matches are recorded under}';

    protected $description = 'Allocate bank credits to reservations (ranked by guest name, amount and date)';

    public function handle(ReservationAllocator $allocator, BankMatching $matching): int
    {
        $user = $this->option('user') ? User::where('email', $this->option('user'))->firstOrFail() : User::where('role', Role::SuperAdmin)->orderBy('id')->firstOrFail();

        if ($id = $this->option('rank')) {
            $line = BankLine::findOrFail($id);
            $this->line("Line {$line->id} {$line->bankDate()} {$line->amount} {$line->narrative()}");
            foreach ($allocator->rank($line, '', 10) as $r) {
                $this->line(sprintf('  EM %d  %3d%%  %s  open %s  diff %s  | %s', $r['movement']->id, $r['score'], $r['movement']->description,
                    Money::decimal($r['remaining']), Money::decimal($r['difference']), implode('; ', $r['reasons'])));
            }

            return self::SUCCESS;
        }

        if ($this->option('auto')) {
            $lines = BankLine::whereNotNull('bank_account_id')->where('status', '!=', 'matched')->where('amount', '>', 0)
                ->whereHas('cycle', fn ($q) => $q->where('status', '!=', 'locked'))->orderBy('booked_on')->orderBy('id')->get();
            $result = $allocator->allocateConfident($lines, $user, (bool) $this->option('dry-run'));
            foreach ($result['allocated'] as $a) {
                $this->line("  line {$a['line']} -> {$a['reservation']} ({$a['score']}%)");
            }
            foreach ($result['failed'] as $line => $why) {
                $this->warn("  line {$line}: {$why}");
            }
            $this->info(count($result['allocated']).' allocated'.($this->option('dry-run') ? ' (dry run)' : '').", {$result['skipped']} left for a person, ".count($result['failed']).' failed.');

            return self::SUCCESS;
        }

        if ($path = $this->option('plan')) {
            $steps = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $ok = $failed = 0;
            foreach ($steps as $step) {
                $line = BankLine::find($step['line'] ?? 0);
                if (! $line) {
                    $this->warn('  missing line '.json_encode($step));
                    $failed++;

                    continue;
                }
                try {
                    DB::transaction(function () use ($step, $line, $allocator, $matching, $user) {
                        if (! empty($step['reservations'])) {
                            $plan = $allocator->plan($line, array_map('intval', $step['reservations']), $step['note'] ?? null);
                        } elseif (! empty($step['transfer_account'])) {
                            $plan = ['parts' => [], 'variances' => [], 'explanations' => [], 'transfer_account_id' => (int) $step['transfer_account'], 'transfer_line_id' => $step['transfer_line'] ?? null];
                        } elseif (! empty($step['explain'])) {
                            $plan = ['parts' => [], 'variances' => [], 'explanations' => [['amount' => Money::fils($line->amount)] + $step['explain']]];
                        } else {
                            throw ValidationException::withMessages(['line' => 'Step has nothing to do.']);
                        }
                        $matching->confirm($line, $plan, $user);
                        if ($this->option('dry-run')) {
                            throw new DryRun;
                        }
                    });
                    $ok++;
                    $this->line("  line {$line->id} done");
                } catch (DryRun) {
                    $ok++;
                    $this->line("  line {$line->id} ok (dry run)");
                } catch (ValidationException $e) {
                    $failed++;
                    $this->warn("  line {$line->id}: ".collect($e->errors())->flatten()->first());
                } catch (Throwable $e) {
                    $failed++;
                    $this->warn("  line {$line->id}: ".$e->getMessage());
                }
            }
            $this->info("{$ok} done".($this->option('dry-run') ? ' (dry run, nothing posted)' : '').", {$failed} failed.");

            return $failed ? self::FAILURE : self::SUCCESS;
        }

        $this->error('Give --rank=LINE, --auto or --plan=FILE.');

        return self::FAILURE;
    }
}

/** Rolls a dry-run step back after it was checked in full. */
class DryRun extends \RuntimeException {}
