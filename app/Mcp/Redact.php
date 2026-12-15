<?php

namespace App\Mcp;

/** What goes into mcp_activity: arguments and answers with secrets removed and file contents left out. */
final class Redact
{
    private const SECRET = ['/token/i', '/password/i', '/secret/i', '/iban/i', '/id_document_ref/i', '/api_key/i'];

    private const BLOB = ['content_base64', 'content', 'base64'];

    public static function arguments(array $args): array
    {
        return self::walk($args, 0);
    }

    public static function response(array $payload): array
    {
        $json = json_encode($payload);

        // Large answers (lists, files) are kept as a summary only.
        if ($json === false || strlen($json) > 20000) {
            return ['summary' => $payload['summary'] ?? null, 'trimmed' => true, 'bytes' => $json === false ? null : strlen($json)];
        }

        return self::walk($payload, 0);
    }

    private static function walk(array $data, int $depth): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::BLOB, true)) {
                $data[$key] = '['.(is_string($value) ? strlen($value) : 0).' bytes left out]';
            } elseif (is_string($key) && $key !== 'confirm_token' && $key !== 'idempotency_key' && self::secret($key)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value) && $depth < 6) {
                $data[$key] = self::walk($value, $depth + 1);
            }
        }

        return $data;
    }

    private static function secret(string $key): bool
    {
        foreach (self::SECRET as $pattern) {
            if (preg_match($pattern, $key)) {
                return true;
            }
        }

        return false;
    }
}
