<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(): View
    {
        return view('users.index', [
            'users' => User::orderBy('name')->get(),
            'invitations' => Invitation::with('inviter')->latest('id')->limit(50)->get(),
            'roles' => Role::cases(),
        ]);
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

            $user->update(['role' => $role, 'is_active' => $active]);
        });

        return back()->with('status', "Updated {$user->name}.");
    }
}
