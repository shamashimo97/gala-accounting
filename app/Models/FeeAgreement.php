<?php

namespace App\Models;

use App\Enums\FeeBasis;
use App\Enums\VatMode;
use App\Models\Concerns\Auditable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Effective-dated management fee terms for one property. Dates are Dubai calendar dates. */
class FeeAgreement extends Model
{
    use Auditable;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fee_percent' => 'decimal:2',
            'fee_basis' => FeeBasis::class,
            'vat_mode' => VatMode::class,
            'valid_from' => 'date',
            'valid_to' => 'date',
            'confirmed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Fee agreements are never deleted; end-date them instead.'));
    }

    public function coversDate(DateTimeInterface|string $date): bool
    {
        $day = is_string($date) ? substr($date, 0, 10) : $date->format('Y-m-d');

        return $this->valid_from->format('Y-m-d') <= $day
            && ($this->valid_to === null || $this->valid_to->format('Y-m-d') >= $day);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    /** e.g. "Management fee 20% + VAT" or "Management fee 15% incl. VAT". */
    public function summary(): string
    {
        $percent = rtrim(rtrim($this->fee_percent, '0'), '.');

        return "Management fee {$percent}%".($this->vat_mode === VatMode::Exclusive ? ' + VAT' : ' incl. VAT');
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class);
    }
}
