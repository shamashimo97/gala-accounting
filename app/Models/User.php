<?php

namespace App\Models;

use App\Enums\Role;
use App\Models\Concerns\Auditable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;

#[Fillable(['name', 'email', 'password', 'role', 'is_active', 'invited_by', 'signup_status', 'requested_role', 'signup_note', 'approved_by', 'approved_at'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use Auditable, HasFactory, Notifiable, TwoFactorAuthenticatable;

    protected $attributes = [
        'role' => 'read_only',
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'is_active' => 'boolean',
            'approved_at' => 'datetime',
        ];
    }

    public const SIGNUP_PENDING = 'pending';

    public const SIGNUP_REJECTED = 'rejected';

    public function isPendingApproval(): bool
    {
        return $this->signup_status === self::SIGNUP_PENDING;
    }

    public function isRejected(): bool
    {
        return $this->signup_status === self::SIGNUP_REJECTED;
    }

    /** @param  \Illuminate\Database\Eloquent\Builder<self>  $query */
    public function scopePendingApproval($query): void
    {
        $query->where('signup_status', self::SIGNUP_PENDING);
    }

    public function hasRole(Role ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function hasConfirmedTwoFactor(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /** When 2FA is required (gala.require_two_factor), writers must confirm it before using the system. */
    public function mustSetUpTwoFactor(): bool
    {
        return config('gala.require_two_factor')
            && $this->role->canWrite()
            && ! $this->hasConfirmedTwoFactor();
    }
}
