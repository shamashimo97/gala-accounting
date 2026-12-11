<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = ['password' => 'Str0ng-Password-1', 'password_confirmation' => 'Str0ng-Password-1'];

    /** Invite as a super admin and return the emailed token. */
    private function invite(string $email = 'new@example.com', Role $role = Role::Accountant): string
    {
        Notification::fake();

        $this->actingAs($this->userWithRole(Role::SuperAdmin))
            ->post('/invitations', ['email' => $email, 'role' => $role->value])
            ->assertSessionHasNoErrors();

        $token = null;
        Notification::assertSentTo(new AnonymousNotifiable, InvitationNotification::class, function ($notification, $channels, $notifiable) use (&$token, $email) {
            $token = $notification->token;

            return $notifiable->routes['mail'] === $email;
        });

        auth()->logout();

        return $token;
    }

    public function test_only_super_admin_can_invite(): void
    {
        Notification::fake();

        foreach ([Role::Accountant, Role::Operations, Role::ReadOnly] as $role) {
            $this->actingAs($this->userWithRole($role))
                ->post('/invitations', ['email' => 'x@example.com', 'role' => 'read_only'])
                ->assertForbidden();
        }

        $this->assertSame(0, Invitation::count());
        Notification::assertNothingSent();
    }

    public function test_invitation_stores_only_a_token_hash_and_is_audited(): void
    {
        $token = $this->invite();
        $invitation = Invitation::sole();

        $this->assertSame(hash('sha256', $token), $invitation->token_hash);

        $log = AuditLog::where('auditable_type', Invitation::class)->where('event', 'created')->sole();
        $this->assertSame($invitation->id, $log->auditable_id);
        $this->assertSame('[redacted]', $log->after['token_hash']);
    }

    public function test_invitee_accepts_and_gets_the_invited_role(): void
    {
        $token = $this->invite('new@example.com', Role::Accountant);

        $this->get("/invitations/{$token}")->assertOk()->assertSee('new@example.com');

        $this->post("/invitations/{$token}", ['name' => 'New Person'] + self::PASSWORD)->assertRedirect('/');

        $user = User::where('email', 'new@example.com')->sole();
        $this->assertSame(Role::Accountant, $user->role);
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull(Invitation::sole()->accepted_at);

        // A writer lands on 2FA setup before anything else.
        $this->get('/')->assertRedirect('/security');
    }

    public function test_invitation_cannot_be_used_twice(): void
    {
        $token = $this->invite();

        $this->post("/invitations/{$token}", ['name' => 'A'] + self::PASSWORD)->assertRedirect('/');
        auth()->logout();

        $this->get("/invitations/{$token}")->assertNotFound();
        $this->post("/invitations/{$token}", ['name' => 'B'] + self::PASSWORD)->assertNotFound();
        $this->assertSame(2, User::count());
    }

    public function test_expired_revoked_or_unknown_tokens_are_rejected(): void
    {
        $token = $this->invite();

        $this->get('/invitations/'.str_repeat('x', 64))->assertNotFound();

        $this->travel(8)->days();
        $this->get("/invitations/{$token}")->assertNotFound();
        $this->post("/invitations/{$token}", ['name' => 'A'] + self::PASSWORD)->assertNotFound();
        $this->travelBack();

        Invitation::sole()->update(['revoked_at' => now()]);
        $this->post("/invitations/{$token}", ['name' => 'A'] + self::PASSWORD)->assertNotFound();

        $this->assertSame(1, User::count());
    }

    public function test_weak_password_is_rejected(): void
    {
        $token = $this->invite();

        $this->post("/invitations/{$token}", ['name' => 'A', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password');
        $this->assertSame(1, User::count());
    }

    public function test_reinviting_revokes_the_old_link_and_existing_users_cannot_be_invited(): void
    {
        $first = $this->invite('dup@example.com');
        $second = $this->invite('dup@example.com');

        $this->get("/invitations/{$first}")->assertNotFound();
        $this->get("/invitations/{$second}")->assertOk();

        $existing = User::factory()->create();
        $this->actingAs($this->userWithRole(Role::SuperAdmin))
            ->post('/invitations', ['email' => strtoupper($existing->email), 'role' => 'read_only'])
            ->assertSessionHasErrors('email');
    }
}
