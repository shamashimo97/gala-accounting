<?php

namespace App\Services\EInvoicing\Connectors;

use App\Services\EInvoicing\AspConnector;
use Illuminate\Support\Facades\Storage;

/**
 * Writes each e-invoice to storage/app/einvoicing/outbox/ for an ASP that collects files (SFTP pickup or
 * a portal upload). Useful for the pilot with an ASP before its API is wired in.
 */
class OutboxConnector implements AspConnector
{
    public function name(): string
    {
        return 'outbox';
    }

    public function canSend(): bool
    {
        return true;
    }

    public function send(string $uuid, string $serial, string $xml): array
    {
        $path = 'einvoicing/outbox/'.preg_replace('/[^A-Za-z0-9-]/', '_', $serial).'_'.$uuid.'.xml';
        Storage::disk('local')->put($path, $xml);

        return ['status' => 'queued', 'reference' => null, 'message' => 'Written to the outbox for the ASP to collect.', 'path' => $path];
    }
}
