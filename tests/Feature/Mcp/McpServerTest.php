<?php

namespace Tests\Feature\Mcp;

use App\Enums\AuditSource;
use App\Enums\Role;
use App\Mcp\Registry;
use App\Models\AuditLog;
use App\Models\Landlord;
use App\Models\McpActivity;
use App\Models\PeriodLock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 8: the MCP endpoint, its sign-in, scopes, two-step confirmation, idempotency and logging. */
class McpServerTest extends TestCase
{
    use CallsMcp;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->userWithRole(Role::SuperAdmin);
    }

    public function test_initialize_and_tools_list(): void
    {
        $this->mcpTokenFor($this->owner);

        $init = $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']]);
        $init->assertOk()->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.serverInfo.name', fn ($n) => is_string($n) && $n !== '');
        $this->assertStringContainsString('management fee', $init->json('result.instructions'));
        $this->assertStringNotContainsString('commission', strtolower($init->json('result.instructions')));

        // A notification gets 202 and no body.
        $this->rpc('notifications/initialized', id: null)->assertStatus(202);

        $tools = collect($this->rpc('tools/list')->assertOk()->json('result.tools'));
        $this->assertGreaterThanOrEqual(140, $tools->count());
        foreach (['whoami', 'book_company_expense', 'run_conversion', 'confirm_match', 'vat_summary', 'generate_audit_pack'] as $name) {
            $this->assertTrue($tools->contains('name', $name), "{$name} is missing from tools/list");
        }
        $tools->each(function (array $tool) {
            $this->assertMatchesRegularExpression('/^[a-z0-9_]{1,64}$/', $tool['name']);
            $this->assertSame('object', $tool['inputSchema']['type']);
            // Gala's cut is the management fee. "Commission" may only mean the booking channel's own charge.
            $text = preg_replace("/(channel's (host |own )?commission|OTA commission)/i", '', $tool['description']);
            $this->assertStringNotContainsStringIgnoringCase('commission', $text, $tool['name'].' says "commission"');
        });

        $this->rpc('ping')->assertOk()->assertJsonPath('result', []);
        $this->rpc('no/such/method')->assertOk()->assertJsonPath('error.code', -32601);
    }

    public function test_a_read_only_token_sees_only_read_tools(): void
    {
        $this->mcpTokenFor($this->owner, ['read']);
        $names = collect($this->rpc('tools/list')->json('result.tools'))->pluck('name');

        $this->assertTrue($names->contains('list_landlords'));
        $this->assertFalse($names->contains('upsert_landlord'));

        $denied = $this->tool('upsert_landlord', ['legal_name' => 'Nope']);
        $this->assertTrue($denied['isError']);
        $this->assertStringContainsString('write:masterdata', $denied['summary']);
        $this->assertSame(0, Landlord::count());
        $this->assertSame('denied', McpActivity::latest('id')->first()->outcome);
    }

    public function test_the_users_role_still_applies(): void
    {
        $operations = $this->userWithRole(Role::Operations);
        $this->mcpTokenFor($operations, ['admin']);

        $result = $this->tool('lock_period', ['month' => '2026-10']);
        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('role does not allow', $result['summary']);
        $this->assertSame(0, PeriodLock::count());
    }

    public function test_sign_in_is_refused_without_a_valid_token(): void
    {
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(401)->assertHeader('WWW-Authenticate');

        $this->mcpToken = 'gga_not-a-real-token';
        $this->rpc('ping')->assertStatus(401);

        $token = $this->mcpTokenFor($this->owner);
        $this->rpc('ping')->assertOk();

        $token->update(['revoked_at' => now()]);
        $this->rpc('ping')->assertStatus(401);

        $this->mcpTokenFor($this->owner, expires: now()->subMinute());
        $this->rpc('ping')->assertStatus(401);

        $this->mcpTokenFor($this->owner, ips: ['203.0.113.0/24']);
        $this->rpc('ping')->assertStatus(403);

        $this->mcpTokenFor($this->owner);
        $this->rpc('ping', headers: ['Origin' => 'https://evil.example'])->assertStatus(403);

        $this->owner->update(['is_active' => false]);
        $this->rpc('ping')->assertStatus(403);
    }

    public function test_the_ip_allowlist_lets_a_listed_address_in(): void
    {
        $this->mcpTokenFor($this->owner, ips: ['203.0.113.0/24']);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->rpc('ping')->assertOk();
    }

    public function test_get_on_the_endpoint_is_not_a_stream(): void
    {
        $this->mcpTokenFor($this->owner);
        $this->withHeaders(['Authorization' => 'Bearer '.$this->mcpToken])->get('/mcp')->assertStatus(405);
    }

    public function test_a_financial_action_is_two_step_and_the_preview_changes_nothing(): void
    {
        $this->mcpTokenFor($this->owner);

        $preview = $this->toolOk('lock_period', ['month' => '2026-10', 'reason' => 'VAT filed']);
        $this->assertTrue($preview['preview']);
        $this->assertNotEmpty($preview['confirm_token']);
        $this->assertSame(0, PeriodLock::count(), 'The preview must not lock anything.');

        // dry_run false without a preview is refused.
        $this->assertTrue($this->tool('lock_period', ['month' => '2026-10', 'dry_run' => false])['isError']);

        // Different arguments are refused.
        $wrong = $this->tool('lock_period', ['month' => '2026-09', 'reason' => 'VAT filed', 'confirm_token' => $preview['confirm_token']]);
        $this->assertTrue($wrong['isError']);
        $this->assertStringContainsString('differ', $wrong['summary']);

        $done = $this->toolOk('lock_period', ['month' => '2026-10', 'reason' => 'VAT filed', 'confirm_token' => $preview['confirm_token']]);
        $this->assertArrayNotHasKey('preview', $done);
        $this->assertSame(1, PeriodLock::count());

        // A confirm token works once.
        $again = $this->tool('lock_period', ['month' => '2026-10', 'reason' => 'VAT filed', 'confirm_token' => $preview['confirm_token']]);
        $this->assertTrue($again['isError']);
    }

    public function test_a_confirm_token_expires(): void
    {
        $this->mcpTokenFor($this->owner);
        $preview = $this->toolOk('lock_period', ['month' => '2026-10']);

        $this->travel(16)->minutes();
        $late = $this->tool('lock_period', ['month' => '2026-10', 'confirm_token' => $preview['confirm_token']]);
        $this->assertTrue($late['isError']);
        $this->assertStringContainsString('expired', $late['summary']);
        $this->assertSame(0, PeriodLock::count());
    }

    public function test_an_idempotency_key_never_acts_twice(): void
    {
        $this->mcpTokenFor($this->owner);

        $first = $this->toolOk('upsert_landlord', ['legal_name' => 'Aisha Al Mansoori', 'type' => 'individual', 'idempotency_key' => 'k-1']);
        $second = $this->toolOk('upsert_landlord', ['legal_name' => 'Aisha Al Mansoori', 'type' => 'individual', 'idempotency_key' => 'k-1']);

        $this->assertSame(1, Landlord::count());
        $this->assertTrue($second['replayed']);
        $this->assertSame($first['data'], $second['data']);

        $clash = $this->tool('upsert_landlord', ['legal_name' => 'Someone else', 'idempotency_key' => 'k-1']);
        $this->assertTrue($clash['isError']);
    }

    public function test_changes_are_audited_as_mcp_with_the_token_name_and_logged(): void
    {
        $this->mcpTokenFor($this->owner);
        $this->toolOk('upsert_landlord', ['legal_name' => 'Aisha Al Mansoori', 'type' => 'individual', 'id_document_ref' => '784-1990-1234567-1', 'bank_iban' => 'AE070331234567890123456']);

        $log = AuditLog::where('event', 'created')->where('auditable_type', Landlord::class)->firstOrFail();
        $this->assertSame(AuditSource::Mcp, $log->source);
        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertSame('Test client', $log->meta['mcp_token']['name']);

        $activity = McpActivity::where('tool', 'upsert_landlord')->firstOrFail();
        $this->assertSame('ok', $activity->outcome);
        $stored = json_encode([$activity->request, $activity->response]);
        $this->assertStringNotContainsString('784-1990-1234567-1', $stored, 'The ID number must not be kept in the MCP log.');
        $this->assertStringNotContainsString('AE070331234567890123456', $stored, 'The IBAN must not be kept in full.');
    }

    public function test_bad_arguments_are_explained(): void
    {
        $this->mcpTokenFor($this->owner);
        $result = $this->tool('lock_period', ['month' => 'October']);
        $this->assertTrue($result['isError']);
        $this->assertNotEmpty($result['problems']);

        $this->rpc('tools/call', ['name' => 'no_such_tool', 'arguments' => (object) []])->assertJsonPath('error.code', -32602);
    }

    public function test_every_screen_action_has_a_tool_or_is_deliberately_left_out(): void
    {
        $registry = app(Registry::class);
        $coverage = $registry->coverage();
        $missing = [];

        foreach (app('router')->getRoutes() as $route) {
            $action = $route->getActionName();
            if (! str_starts_with($action, 'App\\Http\\Controllers\\') || str_contains($action, 'McpController')) {
                continue;
            }
            $short = str_replace('App\\Http\\Controllers\\', '', $action);
            $controller = explode('@', $short)[0];

            $known = isset($coverage[$short]) || isset($coverage[$controller])
                || isset(Registry::FORBIDDEN[$short]) || in_array($short, Registry::UI_ONLY, true) || in_array($controller, Registry::UI_ONLY, true);
            if (! $known) {
                $missing[] = $short;
            }
        }

        $this->assertSame([], $missing, 'Screen actions with no MCP tool: '.implode(', ', $missing));

        // Forbidden actions really have no tool.
        foreach (array_keys(Registry::FORBIDDEN) as $action) {
            $this->assertArrayNotHasKey($action, $coverage, "{$action} is forbidden but a tool covers it.");
        }
        foreach (['unlock_period', 'unlock_bank_cycle', 'confirm_fee_agreement', 'approve_bank_change', 'create_api_token', 'invite_user'] as $name) {
            $this->assertNull($registry->find($name));
        }
    }

    public function test_screen_routes_refuse_a_bearer_token(): void
    {
        $this->mcpTokenFor($this->owner);
        $this->actingAs($this->owner);
        $headers = ['Authorization' => 'Bearer '.$this->mcpToken];

        $this->withHeaders($headers)->post('/period-locks/1/unlock', ['unlock_reason' => 'Trying through the API'])->assertForbidden();
        $this->withHeaders($headers)->post('/api-tokens', ['name' => 'x', 'user_id' => $this->owner->id, 'scopes' => ['admin']])->assertForbidden();
        $this->withHeaders($headers)->get('/')->assertForbidden();
    }
}
