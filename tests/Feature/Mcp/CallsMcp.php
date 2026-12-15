<?php

namespace Tests\Feature\Mcp;

use App\Models\ApiToken;
use App\Models\User;
use App\Support\AuditContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

/** JSON-RPC over HTTP against /mcp, the way a real MCP client calls it. */
trait CallsMcp
{
    protected string $mcpToken = '';

    protected function mcpTokenFor(User $user, array $scopes = ['admin'], array $ips = [], ?\DateTimeInterface $expires = null): ApiToken
    {
        [$token, $plain] = ApiToken::issue($user, 'Test client', $scopes, $ips, $expires);
        $this->mcpToken = $plain;

        return $token;
    }

    protected function rpc(string $method, array $params = [], int|string|null $id = 1, array $headers = []): TestResponse
    {
        // Each HTTP request is a fresh sign-in, as in production: forget whoever the previous call set.
        Auth::forgetGuards();
        app()->forgetInstance(AuditContext::class);

        $message = ['jsonrpc' => '2.0', 'method' => $method] + ($params === [] ? [] : ['params' => $params]) + ($id === null ? [] : ['id' => $id]);

        // Headers go on this request only, so later screen requests in the same test carry no bearer token.
        return $this->postJson('/mcp', $message, ['Authorization' => 'Bearer '.$this->mcpToken] + $headers);
    }

    /** Call a tool; returns structuredContent plus isError. */
    protected function tool(string $name, array $arguments = []): array
    {
        $response = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $response->assertOk();
        $result = $response->json('result');
        $this->assertNotNull($result, 'No result: '.json_encode($response->json()));

        return ($result['structuredContent'] ?? []) + ['isError' => $result['isError']];
    }

    protected function toolOk(string $name, array $arguments = []): array
    {
        $result = $this->tool($name, $arguments);
        $this->assertFalse($result['isError'], "{$name} failed: ".json_encode($result));

        return $result;
    }

    /** Preview, then commit with the confirm_token. Returns the committed result. */
    protected function confirmed(string $name, array $arguments = []): array
    {
        $preview = $this->toolOk($name, $arguments);
        $this->assertTrue($preview['preview'] ?? false, "{$name} did not preview: ".json_encode($preview));

        return $this->toolOk($name, $arguments + ['confirm_token' => $preview['confirm_token']]);
    }
}
