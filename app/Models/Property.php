<?php

namespace App\Models;

use App\Enums\PropertyStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

class Property extends Model
{
    use Auditable, HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => PropertyStatus::class,
            'size_sqft' => 'decimal:2',
            'bedrooms' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Invoice series are per landlord, so a property cannot move between landlords.
        static::updating(function (Property $property) {
            if ($property->isDirty('landlord_id')) {
                throw new LogicException('A property cannot be moved to another landlord. Offboard it and create a new property instead.');
            }
        });

        static::deleting(fn () => throw new LogicException('Properties are never deleted; set the status to offboarded.'));
    }

    /**
     * The address printed on invoices. Defaults to "{Building} {Unit}, {Community}, Dubai, UAE"
     * (e.g. "Urban Oasis 1007, Business Bay, Dubai, UAE") unless an override is set.
     */
    public function invoiceAddress(): ?string
    {
        if (filled($this->invoice_address_override)) {
            return $this->invoice_address_override;
        }

        $line = trim(implode(' ', array_filter([$this->building, $this->unit_no], 'filled')));

        if ($line === '') {
            return null;
        }

        return implode(', ', array_filter([$line, $this->community, 'Dubai', 'UAE'], 'filled'));
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    public function feeAgreements(): HasMany
    {
        return $this->hasMany(FeeAgreement::class)->orderBy('valid_from');
    }

    public function listings(): HasMany
    {
        return $this->hasMany(HostawayListing::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(PropertyStatusHistory::class)->orderBy('effective_from')->orderBy('id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
