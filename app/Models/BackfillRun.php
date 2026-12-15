<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One backfill dry run or commit, with its report. */
class BackfillRun extends Model
{
    public const DRY_RUN = 'dry_run';

    public const COMMIT = 'commit';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['from' => 'date', 'to' => 'date', 'last_day' => 'date', 'report' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function passed(): bool
    {
        return $this->status === 'completed' && ($this->report['ok'] ?? false) === true;
    }
}
