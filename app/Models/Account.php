<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One line of the chart of accounts. Gala Guests' book and the landlord books each have their own codes. */
class Account extends Model
{
    use Auditable;

    public const GALA = 'gala';

    public const LANDLORD = 'landlord';

    // The two accounts the mirror rule is about.
    public const CLIENT_MONEY = '2000';

    /** The bank account that holds landlords' money, and the one that holds Gala Guests' own. */
    public const BANK_CLIENT = '1000';

    public const BANK_OPERATING = '1010';

    public const DUE_FROM_GALA = '1500';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['system' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Accounts are never deleted.'));
    }

    /** Debit-normal accounts show a positive balance when debits exceed credits. */
    public function isDebitNormal(): bool
    {
        return in_array($this->type, ['asset', 'expense'], true);
    }

    public static function of(string $book, string $code): self
    {
        static $cache = [];

        return $cache["{$book}:{$code}"] ??= static::where('book', $book)->where('code', $code)->firstOrFail();
    }
}
