<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\SignUpApprovedNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class UserController extends Controller
{
    public function index(): View
    {
        return view('users.index', [
            'pending' => User::pendingApproval()->oldest('id')->get(),
            'users' => User::where(fn ($q) => $q->whereNull('signup_status')->orWhere('signup_status', '!=', User::SIGNUP_PENDING))->orderBy('name')->get(),
            'invitations' => Invitation::with('inviter')->latest('id')->limit(50)->get(),
            'roles' => Role::cases(),
        ]);
    }

    /** Approve a pending sign-up with the role the owner picks (not necessarily the one asked for). */
    public function approve(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->isPendingApproval() || $user->isRejected(), 422, 'This account is not waiting for approval.');

        $data = $request->validate(['role' => ['required', Rule::enum(Role::class)]]);
        $role = Role::from($data['role']);

        $user->update([
            'role' => $role,
            'is_active' => true,
            'signup_status' => null,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);
        AuditLog::record('signup.approved', $user, meta: ['role' => $role->value, 'requested_role' => $user->requested_role]);

        try {
            $user->notify(new SignUpApprovedNotification);
            $mailed = ' and emailed them';
        } catch (Throwable $e) {
            report($e);
            $mailed = '. The approval email could not be sent, so let them know they can sign in';
        }

        return back()->with('status', "Approved {$user->name} as {$role->label()}{$mailed}.");
    }

    public function reject(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->isPendingApproval(), 422, 'This account is not waiting for approval.');

        $user->update(['signup_status' => User::SIGNUP_REJECTED, 'is_active' => false]);
        AuditLog::record('signup.rejected', $user);

        return back()->with('status', "Rejected the sign-up from {$user->name}.");
    }

    /** A one-time password reset link the owner can pass on by hand (works even when email cannot be sent). */
    public function resetLink(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->is_active, 422, 'Only an active account can get a reset link.');

        $url = route('password.reset', ['token' => Password::broker()->createToken($user), 'email' => $user->email]);
        AuditLog::record('auth.reset_link_created', $user);

        $minutes = config('auth.passwords.users.expire', 60);

        return back()->with('reset_link', ['name' => $user->name, 'url' => $url, 'minutes' => $minutes]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::enum(Role::class)],
            'is_active' => ['required', 'boolean'],
        ]);

        $role = Role::from($data['role']);
        $active = (bool) $data['is_active'];

        DB::transaction(function () use ($request, $user, $role, $active) {
            if ($user->is($request->user()) && ($role !== $user->role || ! $active)) {
                throw ValidationException::withMessages(['role' => 'You cannot change your own role or disable your own account.']);
            }

            $losesSuperAdmin = $user->role === Role::SuperAdmin && $user->is_active && ($role !== Role::SuperAdmin || ! $active);

            if ($losesSuperAdmin && User::where('role', Role::SuperAdmin)->where('is_active', true)->lockForUpdate()->count() <= 1) {
                throw ValidationException::withMessages(['role' => 'At least one active super admin is required.']);
            }

            $user->update(['role' => $role, 'is_active' => $active, 'signup_status' => $active ? null : $user->signup_status]);
        });

        return back()->with('status', "Updated {$user->name}.");
    }
}
