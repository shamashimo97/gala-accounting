<?php

namespace Tests\Feature;

use App\Enums\AuditSource;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\Settings;
use App\Support\AuditContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_update_and_delete_are_logged_with_before_and_after(): void
    {
        $user = User::factory()->create(['name' => 'Before Name']);
        $user->update(['name' => 'After Name']);
        $user->delete();

        $logs = AuditLog::where('auditable_type', User::class)->where('auditable_id', $user->id)->orderBy('id')->get();

        $this->assertSame(['created', 'updated', 'deleted'], $logs->pluck('event')->all());
        $this->assertNull($logs[0]->before);
        $this->assertSame('Before Name', $logs[0]->after['name']);
        $this->assertSame(['name' => 'Before Name'], $logs[1]->before);
        $this->assertSame(['name' => 'After Name'], $logs[1]->after);
        $this->assertSame('After Name', $logs[2]->before['name']);
        $this->assertNull($logs[2]->after);
        $this->assertNotNull($logs[0]->created_at);
    }

    public function test_secrets_are_redacted(): void
    {
        $user = User::factory()->create();
        $user->update(['password' => 'Another-Password-9']);
        $user->forceFill(['two_factor_secret' => encrypt('SECRETSECRET')])->save();

        $raw = AuditLog::all()->map(fn ($log) => $log->getRawOriginal('before').$log->getRawOriginal('after'))->implode('|');

        $this->assertStringNotContainsString($user->fresh()->password, $raw);
        $this->assertStringNotContainsString($user->fresh()->two_factor_secret, $raw);
        $this->assertSame(['password' => '[redacted]'], AuditLog::where('event', 'updated')->orderBy('id')->first()->after);
    }

    public function test_a_save_with_no_changes_writes_nothing(): void
    {
        $user = User::factory()->create();
        $count = AuditLog::count();

        $user->save();
        $user->touch();

        $this->assertSame($count, AuditLog::count());
    }

    public function test_source_is_recorded_and_can_be_scoped(): void
    {
        $context = app(AuditContext::class);
        $this->assertSame(AuditSource::Console, $context->source());

        foreach ([AuditSource::Mcp, AuditSource::Sync, AuditSource::Scheduler] as $source) {
            $user = $context->runAs($source, fn () => User::factory()->create());
            $this->assertSame($source, AuditLog::where('auditable_id', $user->id)->sole()->source);
        }

        $this->assertSame(AuditSource::Console, $context->source());
    }

    public function test_ui_changes_record_the_acting_user_and_ui_source(): void
    {
        $admin = $this->userWithRole(Role::SuperAdmin);
        $payload = array_merge(app(Settings::class)->all(), ['conversion_offset_days' => 21, 'einvoicing_enabled' => 0]);

        $this->actingAs($admin)->put('/settings', ['settings' => $payload])->assertSessionHasNoErrors();

        $log = AuditLog::where('auditable_type', Setting::class)->sole();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame(AuditSource::Ui, $log->source);
        $this->assertSame('created', $log->event);
        $this->assertSame(21, $log->after['value']);
    }

    public function test_audit_rows_cannot_be_changed_through_the_model(): void
    {
        $log = AuditLog::record('test.event');

        try {
            $log->update(['event' => 'tampered']);
            $this->fail('Update should have thrown.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $log->delete();
    }

    public function test_audit_rows_cannot_be_updated_in_the_database(): void
    {
        $log = AuditLog::record('test.event');

        $this->expectException(QueryException::class);
        DB::table('audit_logs')->where('id', $log->id)->update(['event' => 'tampered']);
    }

    public function test_audit_rows_cannot_be_deleted_in_the_database(): void
    {
        $log = AuditLog::record('test.event');

        $this->expectException(QueryException::class);
        DB::table('audit_logs')->where('id', $log->id)->delete();
    }

    public function test_audit_log_screen_lists_and_filters(): void
    {
        $admin = $this->userWithRole(Role::SuperAdmin);
        AuditLog::record('custom.thing');

        $this->actingAs($admin)->get('/audit-log')->assertOk()->assertSee('custom.thing');
        $this->actingAs($admin)->get('/audit-log?event=auth.')->assertOk()->assertDontSee('custom.thing');
        $this->actingAs($admin)->get('/audit-log?source=mcp')->assertOk()->assertDontSee('custom.thing');
        $this->actingAs($admin)->get('/audit-log?source=bogus')->assertSessionHasErrors('source');
    }
}
