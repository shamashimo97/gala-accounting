<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\Transport\ResendApiTransport;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SignUpApprovedNotification;
use App\Notifications\SignUpRequestedNotification;
use App\Support\ViewAs;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class SignUpAndViewAsTest extends TestCase
{
    use RefreshDatabase;

    private function signUp(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->post('/sign-up', $overrides + [
            'name' => 'Asha Accountant',
            'email' => 'Asha@Example.com',
            'requested_role' => 'accountant',
            'signup_note' => 'From the audit firm',
            'password' => 'Str0ng-Password-1',
            'password_confirmation' => 'Str0ng-Password-1',
        ]);
    }

    public function test_sign_up_creates_a_pending_account_and_tells_the_super_admins(): void
    {
        Notification::fake();
        $owner = $this->userWithRole(Role::SuperAdmin);

        $this->get('/sign-up')->assertOk()->assertSee('Request access');
        $this->signUp()->assertRedirect('/login')->assertSessionHas('status');

        $user = User::where('email', 'asha@example.com')->firstOrFail();
        $this->assertTrue($user->isPendingApproval());
        $this->assertFalse($user->is_active);
        $this->assertSame(Role::ReadOnly, $user->role);
        $this->assertSame('accountant', $user->requested_role);
        $this->assertGuest();
        Notification::assertSentTo($owner, SignUpRequestedNotification::class);
        $this->assertDatabaseHas('audit_logs', ['event' => 'signup.requested', 'auditable_id' => $user->id]);
    }

    public function test_nobody_can_sign_up_as_super_admin_or_twice(): void
    {
        $this->signUp(['requested_role' => 'super_admin'])->assertSessionHasErrors('requested_role');
        $this->signUp()->assertRedirect('/login');
        $this->signUp()->assertSessionHasErrors('email');
        $this->assertSame(1, User::count());
    }

    public function test_sign_up_still_works_when_mail_is_down(): void
    {
        config(['mail.default' => 'resend-api', 'services.resend.key' => null]);
        $this->userWithRole(Role::SuperAdmin);

        $this->signUp()->assertRedirect('/login');
        $this->assertTrue(User::where('email', 'asha@example.com')->first()->isPendingApproval());
    }

    public function test_pending_user_cannot_sign_in_and_is_told_why(): void
    {
        $this->signUp();

        $this->post('/login', ['email' => 'asha@example.com', 'password' => 'Str0ng-Password-1'])
            ->assertSessionHasErrors(['email' => "Your sign-up is waiting for the owner's approval. You can sign in once it is approved."]);
        $this->assertGuest();

        // A wrong password gets the usual answer, so the status is not leaked.
        $this->post('/login', ['email' => 'asha@example.com', 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->assertStringNotContainsString('approval', session('errors')->first('email'));
    }

    public function test_owner_sees_pending_sign_ups_and_approves_with_a_chosen_role(): void
    {
        Notification::fake();
        $owner = $this->userWithRole(Role::SuperAdmin);
        $this->signUp();
        $user = User::where('email', 'asha@example.com')->first();

        $this->actingAs($owner)->get('/')->assertSee('1 sign-up waiting for your approval');
        $this->get('/users')->assertOk()->assertSee('Sign-ups waiting for approval')->assertSee('From the audit firm');

        $this->post("/users/{$user->id}/approve", ['role' => 'operations'])->assertRedirect();

        $user->refresh();
        $this->assertTrue($user->is_active);
        $this->assertNull($user->signup_status);
        $this->assertSame(Role::Operations, $user->role);
        $this->assertSame($owner->id, $user->approved_by);
        Notification::assertSentTo($user, SignUpApprovedNotification::class);
        $this->assertDatabaseHas('audit_logs', ['event' => 'signup.approved', 'user_id' => $owner->id, 'auditable_id' => $user->id]);

        auth()->logout();
        $this->post('/login', ['email' => 'asha@example.com', 'password' => 'Str0ng-Password-1'])->assertRedirect();
    }

    public function test_owner_can_reject_and_rejected_user_is_told(): void
    {
        $owner = $this->userWithRole(Role::SuperAdmin);
        $this->signUp();
        $user = User::where('email', 'asha@example.com')->first();

        $this->actingAs($owner)->post("/users/{$user->id}/reject")->assertRedirect();
        $this->assertTrue($user->fresh()->isRejected());
        auth()->logout();

        $this->post('/login', ['email' => 'asha@example.com', 'password' => 'Str0ng-Password-1'])
            ->assertSessionHasErrors(['email' => 'Your sign-up was not approved. Contact the owner if you think this is a mistake.']);
    }

    public function test_only_super_admins_can_approve(): void
    {
        $this->signUp();
        $user = User::where('email', 'asha@example.com')->first();

        $this->actingAs($this->userWithRole(Role::Accountant))->post("/users/{$user->id}/approve", ['role' => 'accountant'])->assertForbidden();
        $this->assertTrue($user->fresh()->isPendingApproval());
    }

    public function test_forgot_password_emails_a_link_that_changes_the_password(): void
    {
        Notification::fake();
        $user = $this->userWithRole(Role::Accountant);

        $this->get('/forgot-password')->assertOk();
        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHas('status');

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use (&$token) {
            $token = $n->token;

            return true;
        });

        $this->get("/reset-password/{$token}?email=".urlencode($user->email))->assertOk();
        $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'N3w-Password-123', 'password_confirmation' => 'N3w-Password-123'])
            ->assertRedirect('/login');
        $this->assertTrue(Hash::check('N3w-Password-123', $user->fresh()->password));

        // The link works once.
        $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'Other-Password-123', 'password_confirmation' => 'Other-Password-123'])
            ->assertSessionHasErrors('email');
    }

    public function test_forgot_password_through_resend_api_sends_over_https(): void
    {
        config(['mail.default' => 'resend-api', 'services.resend.key' => 're_test_key', 'mail.from.address' => 'mazen@galaguests.com']);
        Http::fake([ResendApiTransport::ENDPOINT => Http::response(['id' => 'msg_123'])]);
        $user = $this->userWithRole(Role::Accountant);

        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHas('status');

        Http::assertSent(function (HttpRequest $r) use ($user) {
            return $r->url() === ResendApiTransport::ENDPOINT
                && $r->hasHeader('Authorization', 'Bearer re_test_key')
                && $r['to'] === [$user->email]
                && str_contains($r['from'], 'mazen@galaguests.com')
                && str_contains($r['html'], '/reset-password/');
        });
    }

    public function test_forgot_password_says_so_when_mail_cannot_be_sent(): void
    {
        config(['mail.default' => 'resend-api', 'services.resend.key' => 're_test_key']);
        Http::fake([ResendApiTransport::ENDPOINT => Http::response(['message' => 'domain not verified'], 403)]);
        $user = $this->userWithRole(Role::Accountant);

        $this->from('/forgot-password')->post('/forgot-password', ['email' => $user->email])
            ->assertRedirect('/forgot-password')
            ->assertSessionHasErrors(['email' => 'The reset email could not be sent right now. Ask the owner for a reset link from the Users page.']);
    }

    public function test_owner_can_make_a_one_time_reset_link(): void
    {
        $owner = $this->userWithRole(Role::SuperAdmin);
        $user = $this->userWithRole(Role::Accountant);

        $this->actingAs($owner)->post("/users/{$user->id}/reset-link")->assertRedirect()->assertSessionHas('reset_link');
        $this->assertStringContainsString('/reset-password/', session('reset_link')['url']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.reset_link_created', 'auditable_id' => $user->id]);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_view_as_shows_the_other_users_view_read_only_and_logs_it(): void
    {
        $owner = $this->userWithRole(Role::SuperAdmin);
        $accountant = $this->userWithRole(Role::Accountant);
        $accountant->update(['name' => 'Asha Accountant']);
        $before = $owner->name;

        $this->actingAs($owner)->post("/users/{$accountant->id}/view-as")->assertRedirect('/');
        $this->assertDatabaseHas('audit_logs', ['event' => 'view_as.started', 'user_id' => $owner->id, 'auditable_id' => $accountant->id]);

        // Their view: banner, their name in the rail, and pages they cannot use are gone.
        $this->get('/')->assertOk()->assertSee('Viewing as Asha Accountant')->assertSee('Exit view as');
        $this->get('/users')->assertForbidden();
        $this->get('/insights')->assertForbidden();

        // Read-only: any write is refused before it reaches a controller.
        $this->from('/')->post('/invitations', ['email' => 'x@example.com', 'role' => 'accountant'])->assertRedirect('/')->assertSessionHas('warning');
        $this->put("/users/{$accountant->id}", ['role' => 'read_only', 'is_active' => 1])->assertSessionHas('warning');
        $this->assertSame(Role::Accountant, $accountant->fresh()->role);
        $this->assertDatabaseMissing('invitations', ['email' => 'x@example.com']);

        // Their 2FA page is never shown.
        $this->get('/security')->assertRedirect('/');

        // After each page the signed-in user is the owner again.
        $this->assertSame($owner->id, auth()->id());

        $this->post('/view-as/exit')->assertRedirect('/users');
        $this->assertDatabaseHas('audit_logs', ['event' => 'view_as.ended', 'user_id' => $owner->id, 'auditable_id' => $accountant->id]);
        $this->get('/users')->assertOk()->assertDontSee('Viewing as');
        $this->assertSame($before, $owner->fresh()->name);
    }

    public function test_view_as_is_only_for_super_admins_and_not_for_other_super_admins(): void
    {
        $owner = $this->userWithRole(Role::SuperAdmin);
        $otherAdmin = $this->userWithRole(Role::SuperAdmin);
        $accountant = $this->userWithRole(Role::Accountant);

        $this->actingAs($accountant)->post("/users/{$owner->id}/view-as")->assertForbidden();
        $this->actingAs($owner)->post("/users/{$otherAdmin->id}/view-as")->assertStatus(422);
        $this->actingAs($owner)->post("/users/{$owner->id}/view-as")->assertStatus(422);
        $this->assertNull(session(ViewAs::SESSION_KEY));
    }

    public function test_view_as_ends_if_the_target_is_disabled(): void
    {
        $owner = $this->userWithRole(Role::SuperAdmin);
        $accountant = $this->userWithRole(Role::Accountant);

        $this->actingAs($owner)->post("/users/{$accountant->id}/view-as");
        $accountant->update(['is_active' => false]);

        $this->get('/users')->assertOk()->assertDontSee('Viewing as');
        $this->assertNull(session(ViewAs::SESSION_KEY));
    }

    public function test_view_as_works_for_a_user_without_two_factor(): void
    {
        config(['gala.require_two_factor' => true]);
        $owner = $this->userWithRole(Role::SuperAdmin);
        $ops = $this->userWithRole(Role::Operations, twoFactor: false);

        $this->actingAs($owner)->post("/users/{$ops->id}/view-as");
        $this->get('/')->assertOk()->assertSee('Viewing as');
    }
}
