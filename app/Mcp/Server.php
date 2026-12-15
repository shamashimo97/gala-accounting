<?php

namespace App\Mcp;

use App\Exceptions\PeriodLockedException;
use App\Models\McpActivity;
use App\Models\McpConfirmation;
use App\Models\McpIdempotencyKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * The MCP server: JSON-RPC 2.0 over Streamable HTTP (POST /mcp, JSON responses, stateless).
 * Every tool call is checked twice (the token's scope and the user's role), logged in mcp_activity,
 * and runs with the audit source "mcp" plus the token's name.
 */
final class Server
{
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public const NAME = 'gala-accounting';

    public function __construct(
        private Registry $registry,
        private ArgumentValidator $validator,
        private Sandbox $sandbox,
        private Resources $resources,
        private Prompts $prompts,
    ) {}

    /** @return array<string, mixed>|null null for a notification */
    public function handle(array $message, Call $call): ?array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        if (($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($method)) {
            return $this->error($id, -32600, 'Invalid request.');
        }

        // Notifications (no id) are acknowledged and need no answer.
        if (! array_key_exists('id', $message)) {
            return null;
        }

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'ping' => (object) [],
                'tools/list' => ['tools' => array_values(array_map(fn (Tool $t) => $t->definition(), $this->visibleTools($call)))],
                'tools/call' => $this->callTool($params, $call),
                'resources/list' => ['resources' => $this->resources->list($call)],
                'resources/templates/list' => ['resourceTemplates' => $this->resources->templates()],
                'resources/read' => ['contents' => $this->resources->read((string) ($params['uri'] ?? ''), $call)],
                'prompts/list' => ['prompts' => $this->prompts->list()],
                'prompts/get' => $this->prompts->get((string) ($params['name'] ?? ''), (array) ($params['arguments'] ?? [])),
                default => throw new JsonRpcError(-32601, "Method not found: {$method}"),
            };
        } catch (JsonRpcError $e) {
            $this->log($call, $method, null, 'error', $e->getMessage(), $params, null, 0);

            return $this->error($id, $e->getCode(), $e->getMessage());
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function initialize(array $params): array
    {
        $requested = (string) ($params['protocolVersion'] ?? '');

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false], 'resources' => ['subscribe' => false, 'listChanged' => false], 'prompts' => ['listChanged' => false]],
            'serverInfo' => ['name' => self::NAME, 'title' => 'Gala Guests Accounting', 'version' => '8.0.0'],
            'instructions' => 'Gala Guests Accounting (Dubai). Amounts are AED decimal strings with 2 places; dates are YYYY-MM-DD in Dubai time. '
                .'Gala\'s cut is the "management fee". Financial tools are two-step: call once for a preview and a confirm_token, then again with the same '
                .'arguments plus confirm_token. Send an idempotency_key with every write so a retry never acts twice. Issued tax invoices, credit notes, '
                .'serial counters, period unlocks, audit logs and landlord bank-detail approvals are not available here by design.',
        ];
    }

    /** @return array<string, Tool> the tools this token and user may call at all */
    private function visibleTools(Call $call): array
    {
        return array_filter($this->registry->all(), fn (Tool $tool) => $call->token->hasScope($tool->scope)
            && ($tool->ability === null || Gate::forUser($call->user)->allows($tool->ability)));
    }

    private function callTool(array $params, Call $call): array
    {
        $started = microtime(true);
        $name = (string) ($params['name'] ?? '');
        $args = $params['arguments'] ?? [];
        $args = is_array($args) ? $args : [];

        $tool = $this->registry->find($name) ?? throw new JsonRpcError(-32602, "Unknown tool: {$name}");

        try {
            [$outcome, $payload] = $this->run($tool, $args, $call);
        } catch (Throwable $e) {
            [$outcome, $payload] = ['error', ['summary' => $this->describe($e), 'error' => true]];
        }

        $isError = ($payload['error'] ?? false) === true;
        $this->log($call, 'tools/call', $name, $isError ? ($outcome === 'denied' ? 'denied' : 'error') : $outcome, $payload['summary'] ?? null, $args, $payload, (int) ((microtime(true) - $started) * 1000));

        unset($payload['error']);

        return [
            'content' => [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]],
            'structuredContent' => $payload,
            'isError' => $isError,
        ];
    }

    /** @return array{0: string, 1: array<string, mixed>} outcome and payload */
    private function run(Tool $tool, array $args, Call $call): array
    {
        if (! $call->token->hasScope($tool->scope)) {
            return ['denied', ['summary' => "This token does not have the {$tool->scope} scope.", 'error' => true]];
        }
        if ($tool->ability !== null && Gate::forUser($call->user)->denies($tool->ability)) {
            return ['denied', ['summary' => "{$call->user->name}'s role does not allow this ({$tool->ability}).", 'error' => true]];
        }

        $schema = $tool->definition()['inputSchema'];
        $schema['properties'] = (array) $schema['properties'];
        if ($problems = $this->validator->validate($schema, $args)) {
            return ['error', ['summary' => 'The arguments were not accepted.', 'problems' => $problems, 'error' => true]];
        }

        $key = $args['idempotency_key'] ?? null;
        $confirmToken = $args['confirm_token'] ?? null;
        $dryRun = $args['dry_run'] ?? true;
        unset($args['idempotency_key'], $args['confirm_token'], $args['dry_run']);
        $hash = $this->hash($args);

        if ($tool->isWrite() && $key !== null) {
            $stored = McpIdempotencyKey::where('api_token_id', $call->token->id)->where('key', $key)->first();
            if ($stored) {
                if ($stored->tool !== $tool->name || $stored->arguments_hash !== $hash) {
                    return ['error', ['summary' => 'This idempotency_key was already used for a different call.', 'error' => true]];
                }

                return ['ok', ['replayed' => true] + $stored->response];
            }
        }

        if ($tool->needsConfirmation($args) && $confirmToken === null) {
            if ($dryRun === false) {
                return ['error', ['summary' => 'This action needs a preview first: call without dry_run, then send the confirm_token you get back.', 'error' => true]];
            }

            return ['preview', $this->preview($tool, $args, $hash, $call)];
        }

        $commit = function () use ($tool, $args, $call, $confirmToken, $hash, $key) {
            if ($confirmToken !== null) {
                $this->useConfirmation($confirmToken, $tool, $hash, $call);
            }

            $result = ($tool->handler)($args, $call);
            $payload = ['summary' => $result->summary, 'data' => Present::value($result->data)];

            if ($tool->isWrite() && $key !== null) {
                McpIdempotencyKey::create(['api_token_id' => $call->token->id, 'key' => $key, 'tool' => $tool->name, 'arguments_hash' => $hash, 'response' => $payload]);
            }

            return $payload;
        };

        return ['ok', $tool->isWrite() && $tool->transactional ? DB::transaction($commit) : $commit()];
    }

    private function preview(Tool $tool, array $args, string $hash, Call $call): array
    {
        $previewCall = $call->asPreview();
        $result = $tool->preview
            ? ($tool->preview)($args, $previewCall)
            : $this->sandbox->run(fn () => ($tool->handler)($args, $previewCall));

        $confirmation = McpConfirmation::create([
            'token' => Str::random(40),
            'api_token_id' => $call->token->id,
            'tool' => $tool->name,
            'arguments_hash' => $hash,
            'preview' => ['summary' => $result->summary],
            'expires_at' => now()->addMinutes(McpConfirmation::MINUTES),
        ]);

        return [
            'summary' => 'Preview only, nothing was changed. '.$result->summary,
            'preview' => true,
            'data' => Present::value($result->data),
            'confirm_token' => $confirmation->token,
            'expires_at' => $confirmation->expires_at->copy()->setTimezone(config('gala.timezone'))->toIso8601String(),
            'next' => "Call {$tool->name} again with the same arguments and confirm_token to commit. Numbers shown in a preview (serials, journal refs) are provisional.",
        ];
    }

    private function useConfirmation(string $token, Tool $tool, string $hash, Call $call): void
    {
        $confirmation = McpConfirmation::where('token', $token)->lockForUpdate()->first();

        $problem = match (true) {
            $confirmation === null || $confirmation->api_token_id !== $call->token->id => 'Unknown confirm_token.',
            $confirmation->tool !== $tool->name => "This confirm_token belongs to {$confirmation->tool}.",
            $confirmation->used_at !== null => 'This confirm_token was already used.',
            $confirmation->expires_at->isPast() => 'This confirm_token has expired. Ask for a new preview.',
            $confirmation->arguments_hash !== $hash => 'The arguments differ from the preview. Ask for a new preview.',
            default => null,
        };

        if ($problem !== null) {
            throw new ToolError($problem);
        }

        $confirmation->update(['used_at' => now()]);
    }

    private function hash(array $args): string
    {
        $sort = function ($value) use (&$sort) {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return hash('sha256', json_encode($sort($args), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function describe(Throwable $e): string
    {
        return match (true) {
            $e instanceof ToolError, $e instanceof PeriodLockedException => $e->getMessage(),
            $e instanceof ValidationException => implode(' ', array_unique(collect($e->errors())->flatten()->all())),
            $e instanceof ModelNotFoundException => 'Not found: no '.Str::snake(class_basename($e->getModel()), ' ').' with id '.implode(', ', $e->getIds()).'.',
            $e instanceof AuthorizationException => $e->getMessage() ?: 'Not allowed.',
            $e instanceof HttpException => $e->getMessage() ?: 'Refused ('.$e->getStatusCode().').',
            $e instanceof \LogicException, $e instanceof \DomainException, $e instanceof \InvalidArgumentException => $e->getMessage(),
            default => $this->unexpected($e),
        };
    }

    private function unexpected(Throwable $e): string
    {
        report($e);

        return 'Something went wrong on the server; nothing was saved. The error is in the server log.';
    }

    private function log(Call $call, string $method, ?string $tool, string $outcome, ?string $summary, array $args, ?array $response, int $ms): void
    {
        McpActivity::create([
            'api_token_id' => $call->token->id,
            'user_id' => $call->user->id,
            'method' => $method,
            'tool' => $tool,
            'outcome' => $outcome,
            'summary' => $summary === null ? null : mb_substr($summary, 0, 500),
            'request' => Redact::arguments($args),
            'response' => $response === null ? null : Redact::response($response),
            'duration_ms' => $ms,
            'ip_address' => $call->request?->ip(),
        ]);
    }

    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
