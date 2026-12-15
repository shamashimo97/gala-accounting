<?php

namespace Tests\Feature\Mcp;

use App\Enums\Role;
use App\Models\ApiToken;
use App\Models\McpActivity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 8: Settings → API tokens, System → MCP activity, and the MCP resources and prompts. */
class McpScreensAndResourcesTest extends TestCase
{
    use CallsMcp;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->userWithRole(Role::SuperAdmin);
    }

    public function test_the_owner_creates_a_token_that_is_shown_once_and_can_revoke_it(): void
    {
        $this->actingAs($this->owner)->get(route('api-tokens.index'))->assertOk()->assertSee('Create a token')->assertSee(url('/mcp'));

        $response = $this->post(route('api-tokens.store'), ['name' => 'Claude', 'user_id' => $this->owner->id, 'scopes' => ['read', 'write:finance'],
            'ip_allowlist' => '203.0.113.7, 10.0.0.0/8', 'expires_on' => '2027-06-30']);
        $response->assertRedirect(route('api-tokens.index'))->assertSessionHas('new_token');
        $plain = session('new_token');

        $token = ApiToken::sole();
        $this->assertStringStartsWith('gga_', $plain);
        $this->assertSame(hash('sha256', $plain), $token->token_hash);
        $this->assertSame(['read', 'write:finance'], $token->scopes);
        $this->assertSame(['203.0.113.7', '10.0.0.0/8'], $token->ip_allowlist);

        // Shown on the page the form returns to, then never again.
        $this->get(route('api-tokens.index'))->assertOk()->assertSee($plain);
        $this->get(route('api-tokens.index'))->assertOk()->assertDontSee($plain)->assertSee($token->token_prefix);

        $this->post(route('api-tokens.store'), ['name' => 'Bad', 'user_id' => $this->owner->id, 'scopes' => ['read'], 'ip_allowlist' => 'not-an-ip'])
            ->assertSessionHasErrors('ip_allowlist');

        $this->post(route('api-tokens.revoke', $token))->assertRedirect();
        $this->assertNotNull($token->fresh()->revoked_at);
        $this->assertSame($this->owner->id, $token->fresh()->revoked_by);
    }

    public function test_only_the_owner_manages_tokens(): void
    {
        $accountant = $this->userWithRole(Role::Accountant);
        $this->actingAs($accountant)->get(route('api-tokens.index'))->assertForbidden();
        $this->post(route('api-tokens.store'), ['name' => 'x', 'user_id' => $accountant->id, 'scopes' => ['admin']])->assertForbidden();
        $this->assertSame(0, ApiToken::count());
    }

    public function test_the_mcp_activity_screen_lists_calls(): void
    {
        $this->mcpTokenFor($this->owner, ['read']);
        $this->toolOk('whoami');
        $this->assertSame(1, McpActivity::where('tool', 'whoami')->count());

        $this->actingAs($this->owner)->get(route('mcp-activity.index'))->assertOk()->assertSee('whoami')->assertSee('Test client');
        $this->get(route('mcp-activity.index', ['outcome' => 'denied']))->assertOk()->assertDontSee('whoami');

        $this->actingAs($this->userWithRole(Role::Operations))->get(route('mcp-activity.index'))->assertForbidden();
    }

    public function test_resources_and_prompts(): void
    {
        $this->mcpTokenFor($this->owner, ['read']);

        $list = $this->rpc('resources/list')->assertOk()->json('result.resources');
        $this->assertContains('gg://settings/compliance', array_column($list, 'uri'));
        $this->assertNotEmpty($this->rpc('resources/templates/list')->json('result.resourceTemplates'));

        $compliance = $this->rpc('resources/read', ['uri' => 'gg://settings/compliance'])->assertOk()->json('result.contents.0');
        $this->assertSame('application/json', $compliance['mimeType']);
        $this->assertIsArray(json_decode($compliance['text'], true));

        $this->rpc('resources/read', ['uri' => 'gg://landlords/999'])->assertJsonPath('error.code', -32002);

        $prompts = collect($this->rpc('prompts/list')->json('result.prompts'))->pluck('name');
        $this->assertTrue($prompts->contains('month_end_close'));
        $prompt = $this->rpc('prompts/get', ['name' => 'month_end_close', 'arguments' => ['month' => '2026-10']])->assertOk()->json('result.messages.0.content.text');
        $this->assertStringContainsString('2026-10', $prompt);
        $this->rpc('prompts/get', ['name' => 'month_end_close'])->assertJsonPath('error.code', -32602);
    }

    public function test_a_batch_of_requests_is_answered_in_one_response(): void
    {
        $this->mcpTokenFor($this->owner, ['read']);
        $response = $this->postJson('/mcp', [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'whoami', 'arguments' => (object) []]],
        ], ['Authorization' => 'Bearer '.$this->mcpToken]);

        $response->assertOk();
        $this->assertSame([1, 2], array_column($response->json(), 'id'));
        $this->assertSame($this->owner->id, $response->json('1.result.structuredContent.data.user.id'));
    }
}
