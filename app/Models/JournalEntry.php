<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * A journal entry in Gala Guests' book or in one landlord's book.
 *
 * kind "posted": double-entry lines that move the trial balance.
 * kind "memo": a numbered, dated trace of a stage that moves no money; never in the trial balance.
 *
 * [RULE] Never edited or deleted (refused here and by database triggers). A correction is a reversal
 * (reverses_id) plus a new entry.
 */
class JournalEntry extends Model
{
    public const POSTED = 'posted';

    public const MEMO = 'memo';

    public const STAGES = [
        'S0' => 'Booking confirmed',
        'S1' => 'Pro forma issued',
        'S2' => 'Date of supply',
        'S3a' => 'Guest tax invoice',
        'S3b' => 'Management fee invoice',
        'S3c' => 'Cleaning recovery',
        'S3d' => 'Govt fees transferred',
        'S4' => 'Channel payout received',
        'S6' => 'Govt fees remitted',
        'S7' => 'Owner statement',
        'S8' => 'Payout to landlord',
        'AGT' => 'Commission paid to a booking agent',
        'S9' => 'Cancelled before supply',
        'S10' => 'Changed after supply',
        'S11' => 'Credit note',
        'S12' => 'VAT return paid',
        'VATC' => 'VAT return filed',
        'VATA' => 'VAT adjustment',
        'VATR' => 'Input VAT claim period',
        'TRF' => 'Transfer between bank accounts',
        'BNK' => 'Bank charges and differences',
        'SUSP' => 'Suspense',
        'OPEN' => 'Opening balance',
        'S13' => 'Manual adjustment',
        'EXP' => 'Company expense',
        'PAY' => 'Supplier payment',
    ];

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['entry_date' => 'date', 'amount' => 'decimal:2', 'details' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Journal entries are immutable. Post a reversal instead.'));
        static::deleting(fn () => throw new LogicException('Journal entries cannot be deleted. Post a reversal instead.'));
    }

    /** Entries that still stand: not reversed, and not themselves a reversal. */
    public function scopeStanding(Builder $query): void
    {
        $query->whereNull('reverses_id')->whereDoesntHave('reversal');
    }

    public function scopePosted(Builder $query): void
    {
        $query->where('kind', self::POSTED);
    }

    public function scopeBook(Builder $query, string $book, ?int $landlordId = null): void
    {
        $query->where('book', $book)->when($book === Account::LANDLORD, fn ($q) => $q->where('landlord_id', $landlordId));
    }

    public function bookLabel(): string
    {
        return $this->book === Account::GALA ? 'Gala Guests' : 'Landlord '.$this->landlord?->code;
    }

    public function stageLabel(): ?string
    {
        return $this->stage ? (self::STAGES[$this->stage] ?? $this->stage) : null;
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class)->orderBy('id');
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
