<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class InvitationController extends Controller
{
    /** Super admin: invite someone by email with a role. */
    public function store(Request $request): RedirectResponse
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', Rule::enum(Role::class)],
        ], ['email.unique' => 'A user with this email already exists.']);

        $token = Str::random(64);

        $invitation = DB::transaction(function () use ($data, $token, $request) {
            // Only the latest invitation for an email stays usable.
            Invitation::usable()->where('email', $data['email'])->get()->each->update(['revoked_at' => now()]);

            return Invitation::create([
                'email' => $data['email'],
                'role' => $data['role'],
                'token_hash' => Invitation::hashToken($token),
                'invited_by' => $request->user()->id,
                'expires_at' => now()->addDays(config('gala.invitation_expiry_days')),
            ]);
        });

        Notification::route('mail', $invitation->email)->notify(new InvitationNotification($invitation, $token));

        return back()->with('status', "Invitation sent to {$invitation->email}.");
    }

    public function destroy(Invitation $invitation): RedirectResponse
    {
        abort_unless($invitation->status() === 'pending', 422, 'Only a pending invitation can be revoked.');

        $invitation->update(['revoked_at' => now()]);

        return back()->with('status', "Invitation for {$invitation->email} revoked.");
    }

    /** Guest: the accept form behind the emailed link. */
    public function show(string $token): View
    {
        $invitation = Invitation::findUsableByToken($token);

        abort_if($invitation === null, 404, 'This invitation link is invalid, expired or already used.');

        return view('auth.accept-invitation', ['invitation' => $invitation, 'token' => $token]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = DB::transaction(function () use ($token, $data) {
            $invitation = Invitation::usable()->where('token_hash', Invitation::hashToken($token))->lockForUpdate()->first();

            abort_if($invitation === null, 404, 'This invitation link is invalid, expired or already used.');
            abort_if(User::where('email', $invitation->email)->exists(), 409, 'An account with this email already exists.');

            $user = new User([
                'name' => $data['name'],
                'email' => $invitation->email,
                'password' => $data['password'],
                'role' => $invitation->role,
                'invited_by' => $invitation->invited_by,
            ]);
            $user->email_verified_at = now(); // the emailed link proves ownership of the address
            $user->save();

            $invitation->update(['accepted_at' => now()]);
            AuditLog::record('invitation.accepted', $invitation, meta: ['user_id' => $user->id], userId: $user->id);

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }
}
