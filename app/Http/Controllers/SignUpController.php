<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SignUpRequestedNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use Throwable;

/**
 * Self sign-up for accountants and staff. The account is created disabled and
 * pending; it can sign in only after a super admin approves it and picks its role.
 */
class SignUpController extends Controller
{
    /** Roles someone may ask for. Super admin is never self-service. */
    public static function requestableRoles(): array
    {
        return [Role::Accountant, Role::Operations, Role::ReadOnly];
    }

    public function show(): View
    {
        return view('auth.sign-up', ['roles' => self::requestableRoles()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'requested_role' => ['required', Rule::in(array_map(fn (Role $r) => $r->value, self::requestableRoles()))],
            'signup_note' => ['nullable', 'string', 'max:500'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ], ['email.unique' => 'An account with this email already exists. Use "Forgot your password?" on the sign-in page, or ask the owner.']);

        $user = DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'role' => Role::ReadOnly, // the approver picks the real role
                'is_active' => false,
                'signup_status' => User::SIGNUP_PENDING,
                'requested_role' => $data['requested_role'],
                'signup_note' => $data['signup_note'] ?? null,
            ]);
            AuditLog::record('signup.requested', $user, meta: ['requested_role' => $data['requested_role']], userId: $user->id);

            return $user;
        });

        // Tell the super admins. A mail outage must not lose the request: it is on the Users page either way.
        try {
            $admins = User::where('role', Role::SuperAdmin)->where('is_active', true)->get();
            Notification::send($admins, new SignUpRequestedNotification($user));
        } catch (Throwable $e) {
            report($e);
        }

        return redirect()->route('login')->with('status', 'Thanks, '.$user->name.'. Your request is with the owner. You can sign in as soon as it is approved.');
    }
}
