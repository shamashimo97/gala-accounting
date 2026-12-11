<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;

/**
 * Writes an audit row (who, what, before, after, when, source) for every
 * create, update and delete of the model.
 *
 * Attributes listed in $auditRedacted (plus the model's $hidden attributes)
 * are recorded as "[redacted]" so that secrets never reach the log.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(function ($model) {
            AuditLog::record('created', $model, [], $model->auditValues(array_keys($model->getAttributes())));
        });

        static::updated(function ($model) {
            $keys = array_values(array_diff(array_keys($model->getChanges()), ['updated_at']));

            if ($keys === []) {
                return;
            }

            AuditLog::record('updated', $model, $model->auditValues($keys, original: true), $model->auditValues($keys));
        });

        static::deleted(function ($model) {
            AuditLog::record('deleted', $model, $model->auditValues(array_keys($model->getAttributes())), []);
        });
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public function auditValues(array $keys, bool $original = false): array
    {
        $redacted = array_merge($this->getHidden(), $this->auditRedacted ?? []);
        $values = [];

        foreach ($keys as $key) {
            if (in_array($key, $redacted, true)) {
                $values[$key] = '[redacted]';

                continue;
            }

            $values[$key] = $original ? $this->getOriginal($key) : $this->getAttribute($key);
        }

        return $values;
    }
}
