<?php

namespace App\Services\EInvoicing;

/**
 * Corner 1 to corner 2: how Gala hands an e-invoice to its Accredited Service Provider (ASP).
 *
 * Every ASP has its own API; once one is appointed, add a class implementing this interface and select it
 * with GALA_EINVOICE_CONNECTOR. Nothing else in the app changes: the XML is the same PINT AE document.
 */
interface AspConnector
{
    /** Short name stored on each submission, e.g. "outbox". */
    public function name(): string;

    /** False when no ASP is set up: the screens then offer the XML for download only. */
    public function canSend(): bool;

    /**
     * Hand one PINT AE document to the ASP.
     *
     * @return array{status: string, reference: ?string, message: ?string, path?: ?string, response?: ?array}
     *                                                                                                        status: queued | sent | accepted | rejected | failed
     */
    public function send(string $uuid, string $serial, string $xml): array;
}
