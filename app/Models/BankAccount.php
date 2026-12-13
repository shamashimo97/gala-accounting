<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** One of Gala Guests' bank accounts. Client money and Gala's own money are kept in separate accounts. */
class BankAccount extends Model
{
    use Auditable;

    public const OPERATING = 'operating';

    public const CLIENT_MONEY = 'client_money';

    public const TYPES = ['operating' => 'Operating', 'client_money' => 'Client money', 'card' => 'Card', 'other' => 'Other'];

    protected $guarded = [];

    /** The IBAN never goes into the audit log or a serialised model. */
    protected $hidden = ['iban'];

    protected function casts(): array
    {
        return ['opening_balance' => 'decimal:2', 'opening_date' => 'date', 'active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('A bank account is never deleted. Mark it inactive instead.'));
    }

    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(BankParserProfile::class, 'bank_parser_profile_id');
    }

    public function cycles(): HasMany
    {
        return $this->hasMany(BankCycle::class)->orderBy('from_date');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BankLine::class);
    }

    /** "AE•• •••• 1234": only the last four characters are ever shown. */
    public function maskedIban(): string
    {
        $iban = preg_replace('/\s+/', '', (string) $this->iban);

        return $iban === '' ? 'No IBAN' : '•••• '.substr($iban, -4);
    }

    /** Money that belongs to landlords may only move through a client money account, Gala's own through the others. */
    public function holdsClientMoney(): bool
    {
        return $this->type === self::CLIENT_MONEY;
    }

    public function glCode(): string
    {
        return $this->ledgerAccount->code;
    }
}
