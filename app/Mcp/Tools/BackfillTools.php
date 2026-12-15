<?php

namespace App\Mcp\Tools;

use App\Mcp\Call;
use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Models\BackfillRun;
use App\Services\Backfill\Backfill;

/** Phase 9: the backfill from 2026-10-01 (Owner, admin scope). */
final class BackfillTools
{
    /** @return list<Tool> */
    public static function tools(): array
    {
        $range = ['from' => S::date('Default '.Backfill::START), 'to' => S::date('Default today')];
        $summary = fn (BackfillRun $run) => sprintf('Run %d (%s): %s. %d day(s), %d still blocked, %d mirror failure(s).', $run->id, $run->mode,
            $run->passed() ? 'passed' : $run->status, $run->report['days'] ?? 0, count($run->report['still_blocked'] ?? []), count($run->report['mirror_failures'] ?? []));

        return [
            Tool::make('backfill_readiness', 'What stops the backfill (blockers) and what it will run into (warnings), and the next day it would replay.')
                ->scope('admin')->can('manage-settings')->covers('BackfillController@index')
                ->args($range)
                ->handle(function (array $a) {
                    $r = app(Backfill::class)->readiness($a['from'] ?? Backfill::START, $a['to'] ?? null);

                    return Result::ok($r + ['runs' => BackfillRun::latest('id')->limit(10)->get(['id', 'mode', 'from', 'to', 'status', 'started_at'])],
                        ($r['ok'] ? 'Ready' : count($r['blockers']).' blocker(s)').', '.count($r['warnings']).' warning(s).');
                }),

            Tool::make('get_backfill_run', 'One backfill run\'s full report: documents and journals it made (or would make), per day, bookings still blocked, mirror check.')
                ->scope('admin')->can('manage-settings')->covers('BackfillController@show')
                ->args(['run_id!' => S::int()])
                ->handle(function (array $a) use ($summary) {
                    $run = BackfillRun::findOrFail($a['run_id']);

                    return Result::ok($run, $summary($run));
                }),

            Tool::make('backfill_dry_run', 'Replay the books from 2026-10-01 (or the next day not yet committed) to today inside a rolled-back transaction, and keep only the report. Nothing else changes.')
                ->scope('admin')->can('manage-settings')->ownTransactions()->covers('BackfillController@dryRun')
                ->args($range)
                ->handle(function (array $a, Call $call) use ($summary) {
                    $run = app(Backfill::class)->dryRun($a['from'] ?? Backfill::START, $a['to'] ?? null, $call->user);

                    return Result::ok(['run_id' => $run->id, 'status' => $run->status, 'ok' => $run->passed()] + array_diff_key($run->report ?? [], ['per_day' => 1]), $summary($run));
                }),

            Tool::make('backfill_commit', 'Commit the backfill for real, one day per transaction, stopping at any day whose mirror check fails. The preview is a fresh dry run; the commit issues tax invoices with gapless serials.')
                ->scope('admin')->can('manage-settings')->confirm()->ownTransactions()->covers('BackfillController@commit')
                ->args($range)
                ->preview(function (array $a, Call $call) use ($summary) {
                    $run = app(Backfill::class)->dryRun($a['from'] ?? Backfill::START, $a['to'] ?? null, $call->user);

                    return Result::ok(['run_id' => $run->id, 'ok' => $run->passed()] + array_diff_key($run->report ?? [], ['per_day' => 1]), $summary($run));
                })
                ->handle(function (array $a, Call $call) use ($summary) {
                    $run = app(Backfill::class)->commit($a['from'] ?? Backfill::START, $a['to'] ?? null, $call->user);

                    return Result::ok(['run_id' => $run->id, 'status' => $run->status, 'ok' => $run->passed(), 'last_day' => $run->last_day] + array_diff_key($run->report ?? [], ['per_day' => 1]), $summary($run));
                }),
        ];
    }
}
