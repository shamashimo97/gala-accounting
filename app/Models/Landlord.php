<?php

namespace App\Models;

use App\Enums\LandlordStatus;
use App\Enums\LandlordType;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

class Landlord extends Model
{
    use Auditable, HasFactory;

    protected $guarded = [];

    /** How the owner balance carried on the statements is settled (Owner, 20 Dec 2026). */
    public const PAYOUT_RULES = [
        'monthly' => 'Paid monthly on the 15th',
        'hold' => 'Held by Gala at the owner\'s instruction',
    ];

    /** ID numbers never reach the audit log; only the fact that they changed does. */
    protected array $auditRedacted = ['id_document_ref'];

    protected function casts(): array
    {
        return [
            'type' => LandlordType::class,
            'status' => LandlordStatus::class,
            'id_document_ref' => 'encrypted',
            'vat_registered' => 'boolean',
            'gala_files_return' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // The landlord code is part of every invoice serial: it can never change.
        static::updating(function (Landlord $landlord) {
            if ($landlord->isDirty('code')) {
                throw new LogicException('A landlord code is immutable.');
            }
        });

        static::deleting(fn () => throw new LogicException('Landlords are never deleted; set the status to offboarded.'));
    }

    public function properties(): HasMany
    {
        return $this->hasMany(Property::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function hasBankDetails(): bool
    {
        return filled($this->bank_iban) && filled($this->bank_account_name);
    }
}
