<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** One of Gala Guests' bank accounts, or the cash and crypto it receives outside a bank. */
class BankAccount extends Model
{
    use Auditable;

    public const OPERATING = 'operating';

    public const CLIENT_MONEY = 'client_money';

    /** One bank account that holds landlords' money and Gala Guests' own together (Gala Guests has only one). */
    public const COMBINED = 'combined';

    /** Money that never reaches a bank: guests who pay in cash or crypto. Recorded by hand, no statement. */
    public const CASH = 'cash';

    public const CRYPTO = 'crypto';

    /** A payment link / card processor (Nomod, Tabby): guests' money in transit before it is paid out to the bank. */
    public const CARD = 'card';

    public const TYPES = [
        'combined' => 'Client money and Gala Guests\' own (one account)', 'client_money' => 'Client money', 'operating' => 'Operating',
        'cash' => 'Cash in hand', 'crypto' => 'Crypto wallet', 'card' => 'Payment link / card processor (guest money in transit)', 'other' => 'Other',
    ];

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

    /**
     * Money that belongs to landlords may only move through an account that holds client money. A dedicated client
     * money account takes nothing else; a combined account, cash and crypto take landlords' money and Gala's own.
     */
    public function holdsClientMoney(): bool
    {
        return in_array($this->type, [self::CLIENT_MONEY, self::COMBINED, self::CASH, self::CRYPTO, self::CARD], true);
    }

    /** Takes both landlords' money and Gala Guests' own, so no segregation rule applies inside it. */
    public function isMixed(): bool
    {
        return in_array($this->type, [self::COMBINED, self::CASH, self::CRYPTO, self::CARD], true);
    }

    /** Cash and crypto: there is no statement, every movement is recorded by a person. */
    public function recordedByHand(): bool
    {
        return in_array($this->type, [self::CASH, self::CRYPTO], true);
    }

    /** @return list<string> the expected movements (by account_type) this account can settle */
    public function expectedTypes(): array
    {
        return match (true) {
            $this->isMixed() => ['any', self::CLIENT_MONEY, self::OPERATING],
            $this->holdsClientMoney() => ['any', self::CLIENT_MONEY],
            default => ['any', self::OPERATING],
        };
    }

    public function glCode(): string
    {
        return $this->ledgerAccount->code;
    }
}
