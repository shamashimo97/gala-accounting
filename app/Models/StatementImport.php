<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One uploaded channel payout statement or bank statement. The file is kept; its lines are never edited. */
class StatementImport extends Model
{
    public const CHANNEL_PAYOUT = 'channel_payout';

    public const BANK = 'bank';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['from_date' => 'date', 'to_date' => 'date', 'opening_balance' => 'decimal:2', 'closing_balance' => 'decimal:2', 'preview' => 'array', 'confirmed_at' => 'datetime'];
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function payoutLines(): HasMany
    {
        return $this->hasMany(ChannelPayoutLine::class)->orderBy('line_no');
    }

    public function bankLines(): HasMany
    {
        return $this->hasMany(BankLine::class)->orderBy('line_no');
    }

    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }
}
