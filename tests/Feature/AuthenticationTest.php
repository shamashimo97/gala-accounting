<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_sent_to_login(): void
    {
        foreach (['/', '/users', '/settings', '/period-locks', '/audit-log', '/security'] as $uri) {
            $this->get($uri)->assertRedirect('/login');
        }
    }

    public function test_there_is_no_public_sign_up(): void
    {
        $this->assertFalse(Route::has('register'));
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['name' => 'X', 'email' => 'x@example.com', 'password' => 'Password12345', 'password_confirmation' => 'Password12345'])
            ->assertNotFound();
        $this->assertSame(0, User::count());
    }

    public function test_login_page_renders(): void
    {
        $this->get('/login')->assertOk()->assertSee('Sign in');
    }

    public function test_read_only_user_can_sign_in_without_two_factor(): void
    {
        $user = $this->userWithRole(Role::ReadOnly, twoFactor: false);

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->get('/')->assertOk();

        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.login', 'user_id' => $user->id, 'source' => 'ui']);
    }

    public function test_wrong_password_is_rejected_and_logged(): void
    {
        $user = $this->userWithRole(Role::ReadOnly);

        $this->post('/login', ['email' => $user->email, 'password' => 'nope'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(1, AuditLog::where('event', 'auth.login_failed')->count());
    }

    public function test_disabled_user_cannot_sign_in(): void
    {
        $user = User::factory()->create(['is_active' => false]);

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_user_disabled_mid_session_is_signed_out(): void
    {
        $user = $this->userWithRole(Role::ReadOnly);
        $this->actingAs($user)->get('/')->assertOk();

        $user->update(['is_active' => false]);

        $this->get('/')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_user_with_two_factor_is_challenged_at_login(): void
    {
        $user = $this->userWithRole(Role::Accountant);

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();

        $this->post('/two-factor-challenge', ['recovery_code' => 'recovery-code-1'])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_two_factor_is_optional_by_default(): void
    {
        $this->assertFalse(config('gala.require_two_factor'));

        foreach ([Role::SuperAdmin, Role::Accountant, Role::Operations] as $role) {
            $user = $this->userWithRole($role, twoFactor: false);

            $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/');
            $this->assertAuthenticatedAs($user);
            $this->get('/')->assertOk();
            $this->get('/settings')->assertOk();
            $this->get('/security')->assertOk()->assertSee('Set up two-factor authentication');
            auth()->logout();
        }
    }

    public function test_writers_without_two_factor_are_forced_to_set_it_up_when_required(): void
    {
        config(['gala.require_two_factor' => true]);

        foreach ([Role::SuperAdmin, Role::Accountant, Role::Operations] as $role) {
            $user = $this->userWithRole($role, twoFactor: false);

            $this->actingAs($user)->get('/')->assertRedirect('/security');
            $this->actingAs($user)->get('/settings')->assertRedirect('/security');
            $this->actingAs($user)->get('/security')->assertOk()->assertSee('Set up two-factor authentication');
        }
    }

    public function test_writers_with_confirmed_two_factor_can_use_the_app(): void
    {
        foreach ([Role::SuperAdmin, Role::Accountant, Role::Operations] as $role) {
            $this->actingAs($this->userWithRole($role))->get('/')->assertOk();
        }
    }

    public function test_two_factor_that_is_enabled_but_not_confirmed_does_not_count(): void
    {
        config(['gala.require_two_factor' => true]);
        $user = $this->userWithRole(Role::Accountant, twoFactor: false);
        $user->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP')])->saveQuietly();

        $this->actingAs($user)->get('/')->assertRedirect('/security');
        $this->actingAs($user)->get('/security')->assertOk()->assertSee('Scan this QR code');
    }

    public function test_role_gates(): void
    {
        $matrix = [
            '/users' => [Role::SuperAdmin],
            '/audit-log' => [Role::SuperAdmin, Role::Accountant, Role::ReadOnly],
            '/settings' => Role::cases(),
            '/period-locks' => Role::cases(),
        ];

        foreach ($matrix as $uri => $allowed) {
            foreach (Role::cases() as $role) {
                $response = $this->actingAs($this->userWithRole($role))->get($uri);
                in_array($role, $allowed, true) ? $response->assertOk() : $response->assertForbidden();
            }
        }
    }
}
