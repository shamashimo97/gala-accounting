<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_changes_a_role_and_the_change_is_audited(): void
    {
        $admin = $this->userWithRole(Role::SuperAdmin);
        $user = $this->userWithRole(Role::ReadOnly);

        $this->actingAs($admin)->put("/users/{$user->id}", ['role' => 'operations', 'is_active' => 1])->assertSessionHasNoErrors();

        $this->assertSame(Role::Operations, $user->fresh()->role);

        $log = AuditLog::where('event', 'updated')->where('auditable_type', User::class)->where('auditable_id', $user->id)->sole();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame('ui', $log->source->value);
        $this->assertSame(['role' => 'read_only'], $log->before);
        $this->assertSame(['role' => 'operations'], $log->after);
    }

    public function test_non_admins_cannot_manage_users(): void
    {
        $target = $this->userWithRole(Role::ReadOnly);

        $this->actingAs($this->userWithRole(Role::Accountant))
            ->put("/users/{$target->id}", ['role' => 'super_admin', 'is_active' => 1])
            ->assertForbidden();

        $this->assertSame(Role::ReadOnly, $target->fresh()->role);
    }

    public function test_admin_cannot_demote_or_disable_themselves(): void
    {
        $admin = $this->userWithRole(Role::SuperAdmin);
        $this->userWithRole(Role::SuperAdmin);

        $this->actingAs($admin)->put("/users/{$admin->id}", ['role' => 'read_only', 'is_active' => 1])->assertSessionHasErrors('role');
        $this->actingAs($admin)->put("/users/{$admin->id}", ['role' => 'super_admin', 'is_active' => 0])->assertSessionHasErrors('role');

        $this->assertTrue($admin->fresh()->is_active);
        $this->assertSame(Role::SuperAdmin, $admin->fresh()->role);
    }

    public function test_create_admin_command_bootstraps_the_first_super_admin(): void
    {
        $this->artisan('gala:create-admin', ['--name' => 'First Admin', '--email' => 'Admin@Example.com'])
            ->expectsQuestion('Password (min 12 chars, mixed case, a number)', 'Str0ng-Password-1')
            ->assertSuccessful();

        $user = User::sole();
        $this->assertSame('admin@example.com', $user->email);
        $this->assertSame(Role::SuperAdmin, $user->role);
        $this->assertFalse($user->mustSetUpTwoFactor());
        $this->assertDatabaseHas('audit_logs', ['event' => 'created', 'auditable_type' => User::class, 'source' => 'console']);
    }

    public function test_create_admin_command_can_print_a_one_time_link_instead_of_asking_for_a_password(): void
    {
        $this->artisan('gala:create-admin', ['--name' => 'First Admin', '--email' => 'admin@example.com', '--link' => true])
            ->expectsOutputToContain('/reset-password/')
            ->assertSuccessful();

        $user = User::sole();
        $this->assertSame(Role::SuperAdmin, $user->role);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'admin@example.com']);

        // The link works once: the admin sets their own password through it.
        $token = Password::broker()->createToken($user);
        $this->post(route('password.update'), ['token' => $token, 'email' => $user->email, 'password' => 'Str0ng-Password-1', 'password_confirmation' => 'Str0ng-Password-1'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Str0ng-Password-1', $user->fresh()->password));
    }
}
