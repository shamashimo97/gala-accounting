<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A bearer token for the MCP server (Settings → API tokens). Only the SHA-256 of the token is stored;
 * the token itself is shown once, when it is created. The token acts as its user: every call needs the
 * token's scope AND the user's role.
 */
class ApiToken extends Model
{
    use Auditable;

    public const SCOPES = [
        'read' => 'Read everything the user can see',
        'write:masterdata' => 'Landlords, properties, fee agreements, listings, channels, suppliers',
        'write:documents' => 'Upload and attach files, read them, pro formas',
        'write:finance' => 'Expenses, invoices, statements, payouts, bank, ledger, VAT, reconciliation',
        'admin' => 'Settings, company profile, period locks',
    ];

    public const PREFIX = 'gga_';

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'ip_allowlist' => 'array',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return array{0: self, 1: string} the saved token and the plain text, which is never stored */
    public static function issue(User $user, string $name, array $scopes, array $ipAllowlist = [], ?\DateTimeInterface $expiresAt = null, ?User $createdBy = null): array
    {
        $plain = self::PREFIX.Str::random(48);

        $token = self::create([
            'name' => $name,
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plain),
            'token_prefix' => substr($plain, 0, 10),
            'scopes' => array_values(array_intersect(array_keys(self::SCOPES), $scopes)),
            'ip_allowlist' => $ipAllowlist ?: null,
            'expires_at' => $expiresAt,
            'created_by' => ($createdBy ?? $user)->id,
        ]);

        return [$token, $plain];
    }

    public static function findByPlain(string $plain): ?self
    {
        return self::where('token_hash', hash('sha256', $plain))->first();
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function allowsIp(?string $ip): bool
    {
        $list = array_filter($this->ip_allowlist ?? []);

        if ($list === []) {
            return true;
        }

        foreach ($list as $entry) {
            if (IpUtils::checkIp((string) $ip, trim($entry))) {
                return true;
            }
        }

        return false;
    }

    public function hasScope(string $scope): bool
    {
        $scopes = $this->scopes ?? [];

        // admin implies every write scope; any write scope implies read.
        return in_array($scope, $scopes, true)
            || in_array('admin', $scopes, true)
            || ($scope === 'read' && $scopes !== []);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
