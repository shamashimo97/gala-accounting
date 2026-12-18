<?php

namespace App\Support;

use App\Models\User;

/**
 * "View as": a super admin sees the app exactly as another user does, read-only.
 * The session holds the target's id; ApplyViewAs swaps the signed-in user for
 * each GET request and refuses every write. The real user is kept on the request.
 */
class ViewAs
{
    public const SESSION_KEY = 'view_as_user_id';

    public const REAL_USER = 'view_as_real_user';

    /** The super admin behind the current request, when they are viewing as someone else. */
    public static function realUser(): ?User
    {
        $request = app()->bound('request') ? request() : null;

        return $request?->attributes->get(self::REAL_USER);
    }

    public static function active(): bool
    {
        return self::realUser() !== null;
    }

    /** Super admins can view as any active, approved user who is not a super admin and not themselves. */
    public static function canView(User $viewer, User $target): bool
    {
        return $viewer->hasRole(\App\Enums\Role::SuperAdmin)
            && ! $viewer->is($target)
            && ! $target->hasRole(\App\Enums\Role::SuperAdmin)
            && $target->is_active
            && $target->signup_status === null;
    }
}
