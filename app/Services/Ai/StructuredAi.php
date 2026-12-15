<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\RateLimitException;
use Illuminate\Support\Facades\Log;

/**
 * One structured-output request to the Anthropic API. Returns the decoded JSON, or null on any
 * failure: every caller has a fallback (a person does it), so AI is never required.
 */
class StructuredAi
{
    public function configured(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    public function ask(array $content, array $schema, string $effort, string $label): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        try {
            $message = $this->client()->messages->create(
                model: (string) config('services.anthropic.model', 'claude-opus-5-5'),
                maxTokens: 16000,
                messages: [['role' => 'user', 'content' => $content]],
                outputConfig: ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => $schema]],
            );
        } catch (AuthenticationException) {
            Log::warning("{$label}: the API key was refused.");

            return null;
        } catch (RateLimitException) {
            Log::warning("{$label}: rate limited.");

            return null;
        } catch (APIStatusException $e) {
            Log::warning("{$label}: request failed.", ['status' => $e->getCode(), 'type' => $e->getType()]);

            return null;
        } catch (APIConnectionException) {
            Log::warning("{$label}: could not reach the API.");

            return null;
        }

        if ($message->stopReason !== 'end_turn') {
            Log::warning("{$label}: no complete answer.", ['stop_reason' => $message->stopReason]);

            return null;
        }

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);

                return is_array($data) ? $data : null;
            }
        }

        return null;
    }

    protected function client(): Client
    {
        return new Client(apiKey: (string) config('services.anthropic.key'));
    }
}
