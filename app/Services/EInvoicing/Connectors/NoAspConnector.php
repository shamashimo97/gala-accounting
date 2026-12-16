<?php

namespace App\Services\EInvoicing\Connectors;

use App\Services\EInvoicing\AspConnector;
use LogicException;

/** No ASP appointed yet: e-invoices can be generated, validated and downloaded, never sent. */
class NoAspConnector implements AspConnector
{
    public function name(): string
    {
        return 'none';
    }

    public function canSend(): bool
    {
        return false;
    }

    public function send(string $uuid, string $serial, string $xml): array
    {
        throw new LogicException('No Accredited Service Provider is set up (GALA_EINVOICE_CONNECTOR).');
    }
}
