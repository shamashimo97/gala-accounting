<?php

namespace App\Services\EInvoicing;

use App\Models\Company;
use App\Models\Document;
use App\Support\Money;
use DOMDocument;
use DOMElement;
use LogicException;

/**
 * Turns an issued tax invoice or credit note into a PINT AE UBL 2.1 document.
 *
 * [RULE] Read-only: the issued document and its frozen payload are the source; nothing is recalculated
 * except splitting VAT by category, which must equal the document's totals (checked by EInvoiceReadiness).
 * The seller's structured address and licence come from the current company profile.
 */
class PintAeBuilder
{
    private const NS = [
        'Invoice' => 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2',
        'CreditNote' => 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2',
        'cac' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
        'cbc' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
    ];

    private DOMDocument $dom;

    /** A stable UUID per document (IBT-?? / ibr-193-ae): the same document always exports with the same UUID. */
    public static function uuid(Document $document): string
    {
        $h = hash('sha256', 'gala-einvoice:'.$document->id.':'.$document->content_hash);

        return sprintf('%s-%s-5%s-%s%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3),
            dechex(8 | (hexdec($h[16]) & 3)), substr($h, 17, 3), substr($h, 20, 12));
    }

    public function build(Document $document): string
    {
        if ($document->type->isProForma()) {
            throw new LogicException('A pro forma is not an invoice and is never exchanged electronically.');
        }

        $d = $document->data();
        $credit = $document->type->isCreditNote();
        $root = $credit ? 'CreditNote' : 'Invoice';
        $guest = $document->type->isGuestSide();
        $company = Company::current();

        $this->dom = new DOMDocument('1.0', 'UTF-8');
        $this->dom->formatOutput = true;
        $doc = $this->dom->createElementNS(self::NS[$root], $root);
        $doc->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', self::NS['cac']);
        $doc->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', self::NS['cbc']);
        $this->dom->appendChild($doc);

        $this->cbc($doc, 'CustomizationID', PintAe::CUSTOMIZATION_ID);
        $this->cbc($doc, 'ProfileID', PintAe::PROFILE_ID);
        $this->cbc($doc, 'ProfileExecutionID', PintAe::transactionType(disclosedAgent: $guest));
        $this->cbc($doc, 'ID', $document->serial);
        $this->cbc($doc, 'UUID', self::uuid($document));
        $this->cbc($doc, 'IssueDate', $document->issue_date->format('Y-m-d'));
        $gross = Money::fils($d['totals']['gross']);
        $supply = $d['date_of_supply'] ?? null;
        $taxPoint = $supply && $supply < $document->issue_date->format('Y-m-d') ? $supply : null; // ibr-141-ae
        $note = $credit && filled($d['credit']['reason'] ?? null) ? mb_substr((string) $d['credit']['reason'], 0, 500) : null;

        // UBL 2.1 element order differs between Invoice and CreditNote.
        if ($credit) {
            if ($taxPoint) {
                $this->cbc($doc, 'TaxPointDate', $taxPoint);
            }
            $this->cbc($doc, 'CreditNoteTypeCode', PintAe::CREDIT_NOTE);
            if ($note) {
                $this->cbc($doc, 'Note', $note);
            }
        } else {
            // Fee invoices are settled on issue, by deduction from the rent Gala holds for the landlord.
            $this->cbc($doc, 'DueDate', $document->issue_date->format('Y-m-d'));
            $this->cbc($doc, 'InvoiceTypeCode', PintAe::INVOICE);
            if ($taxPoint) {
                $this->cbc($doc, 'TaxPointDate', $taxPoint);
            }
        }
        $this->cbc($doc, 'DocumentCurrencyCode', 'AED');
        $this->cbc($doc, 'BuyerReference', (string) ($d['stay']['hostaway_reservation_id'] ?? $document->reservation_id));

        if (! empty($d['stay']['check_in'])) {
            $period = $this->cac($doc, 'InvoicePeriod');
            $this->cbc($period, 'StartDate', $d['stay']['check_in']);
            $this->cbc($period, 'EndDate', $d['stay']['check_out']);
        }

        if ($credit) {
            $ref = $this->cac($this->cac($doc, 'BillingReference'), 'InvoiceDocumentReference');
            $this->cbc($ref, 'ID', $d['credit']['credits_serial']);
            $this->cbc($ref, 'IssueDate', $d['credit']['credits_issue_date']);
        }

        // Parties. Guest side: the landlord supplies (Gala bills as disclosed agent) to the guest.
        $landlord = $document->landlord;
        $landlordParty = [
            'name' => $d[$guest ? 'supplier' : 'recipient']['name'], 'trn' => $d[$guest ? 'supplier' : 'recipient']['trn'],
            'street' => $d[$guest ? 'supplier' : 'recipient']['address'] ?: 'Dubai', 'city' => 'Dubai', 'emirate' => 'DXB',
            'identifier' => $landlord?->code, 'licence' => null, 'authority' => null,
        ];
        $galaParty = [
            'name' => $company->legal_name, 'trn' => $company->trn, 'street' => $company->address_street ?: $company->address,
            'city' => $company->address_city ?: 'Dubai', 'emirate' => $company->emirate ?: 'DXB',
            'identifier' => null, 'licence' => $company->trade_licence_no, 'authority' => $company->trade_licence_authority,
        ];
        $guestParty = ['name' => $d['recipient']['name'] ?: 'Guest', 'trn' => null, 'street' => null, 'city' => null, 'emirate' => null, 'identifier' => null, 'licence' => null, 'authority' => null];

        $this->party($this->cac($doc, 'AccountingSupplierParty'), $guest ? $landlordParty : $galaParty);
        $this->party($this->cac($doc, 'AccountingCustomerParty'), $guest ? $guestParty : $landlordParty);

        $means = $this->cac($doc, 'PaymentMeans');
        $this->cbc($means, 'PaymentMeansCode', $guest ? PintAe::PAYMENT_CREDIT_TRANSFER : PintAe::PAYMENT_CLEARING);

        // VAT breakdown by category.
        $lines = $this->lines($d);
        $breakdown = [];
        foreach ($lines as $line) {
            $key = $line['category'].'|'.$line['percent'];
            $breakdown[$key] ??= ['category' => $line['category'], 'percent' => $line['percent'], 'taxable' => 0, 'vat' => 0];
            $breakdown[$key]['taxable'] += $line['net'];
            $breakdown[$key]['vat'] += $line['vat'];
        }
        $vat = Money::fils($d['totals']['vat']);
        $taxTotal = $this->cac($doc, 'TaxTotal');
        $this->amount($taxTotal, 'TaxAmount', $vat);
        foreach ($breakdown as $b) {
            $sub = $this->cac($taxTotal, 'TaxSubtotal');
            $this->amount($sub, 'TaxableAmount', $b['taxable']);
            $this->amount($sub, 'TaxAmount', $b['vat']);
            $this->taxCategory($this->cac($sub, 'TaxCategory'), $b['category'], $b['percent']);
        }

        $net = Money::fils($d['totals']['net']);
        $total = $this->cac($doc, 'LegalMonetaryTotal');
        $this->amount($total, 'LineExtensionAmount', array_sum(array_column($lines, 'net')));
        $this->amount($total, 'TaxExclusiveAmount', $net);
        $this->amount($total, 'TaxInclusiveAmount', $gross);
        $this->amount($total, 'PayableAmount', $gross);

        foreach ($lines as $i => $line) {
            $el = $this->cac($doc, $credit ? 'CreditNoteLine' : 'InvoiceLine');
            $this->cbc($el, 'ID', (string) ($i + 1));
            $qty = $this->cbc($el, $credit ? 'CreditedQuantity' : 'InvoicedQuantity', $this->qty($line['quantity']));
            $qty->setAttribute('unitCode', $line['unit']);
            $this->amount($el, 'LineExtensionAmount', $line['net']);
            $item = $this->cac($el, 'Item');
            $this->cbc($item, 'Description', $line['description']);
            $this->cbc($item, 'Name', mb_substr($line['description'], 0, 100));
            $this->taxCategory($this->cac($item, 'ClassifiedTaxCategory'), $line['category'], $line['percent']);
            $price = $this->cac($el, 'Price');
            $this->amount($price, 'PriceAmount', $line['price']);
            $base = $this->cbc($price, 'BaseQuantity', '1');
            $base->setAttribute('unitCode', $line['unit']);
            // AE extension: the line's VAT and its VAT-inclusive amount (BTAE-08, BTAE-10).
            $ext = $this->cac($el, 'ItemPriceExtension');
            $this->amount($ext, 'Amount', $line['net'] + $line['vat']);
            $this->amount($this->cac($ext, 'TaxTotal'), 'TaxAmount', $line['vat']);
        }

        return $this->dom->saveXML();
    }

    /** @return list<array{description: string, quantity: float, unit: string, price: int, net: int, vat: int, category: string, percent: ?string}> */
    public function lines(array $d): array
    {
        return array_map(function (array $l) {
            $net = Money::fils($l['net']);
            $qty = (float) $l['quantity'] ?: 1.0;
            // ibr-027/028: prices are never negative; a negative line carries the sign on the quantity.
            if ($net < 0) {
                $qty = -abs($qty);
            }
            $category = $this->category($l['tax_code'] ?? null, $l['vat_rate'] ?? null);

            return [
                'description' => (string) $l['description'], 'quantity' => $qty, 'unit' => 'C62',
                'price' => (int) round(abs($net) / abs($qty)), 'net' => $net, 'vat' => Money::fils($l['vat']),
                'category' => $category, 'percent' => $category === 'S' ? number_format((float) $l['vat_rate'], 2, '.', '') : null,
            ];
        }, $d['lines']);
    }

    /** S standard rated, Z zero rated, E exempt, O outside the scope of VAT (also every line of an unregistered supplier). */
    private function category(?string $taxCode, mixed $rate): string
    {
        return match (true) {
            $taxCode === null => 'O',
            str_starts_with($taxCode, 'SR') => 'S',
            str_starts_with($taxCode, 'ZR') => 'Z',
            str_starts_with($taxCode, 'EX') => 'E',
            default => ((float) $rate) > 0 ? 'S' : 'O',
        };
    }

    private function party(DOMElement $wrapper, array $p): void
    {
        $party = $this->cac($wrapper, 'Party');
        $registered = PintAe::validTrn($p['trn']);
        $endpoint = $this->cbc($party, 'EndpointID', $registered ? PintAe::tin($p['trn']) : PintAe::ENDPOINT_NON_LIVE_BUYER);
        $endpoint->setAttribute('schemeID', PintAe::EAS);
        if (filled($p['identifier']) && ! $registered) {
            $this->cbc($this->cac($party, 'PartyIdentification'), 'ID', $p['identifier']); // IBT-046 buyer identifier
        }
        if (filled($p['street'])) {
            $address = $this->cac($party, 'PostalAddress');
            $this->cbc($address, 'StreetName', mb_substr(preg_replace('/\s+/', ' ', (string) $p['street']), 0, 200));
            $this->cbc($address, 'CityName', $p['city'] ?: 'Dubai');
            $this->cbc($address, 'CountrySubentity', $p['emirate'] ?: 'DXB');
            $this->cbc($this->cac($address, 'Country'), 'IdentificationCode', 'AE');
        }
        if ($registered) {
            $tax = $this->cac($party, 'PartyTaxScheme');
            $this->cbc($tax, 'CompanyID', $p['trn']);
            $this->cbc($this->cac($tax, 'TaxScheme'), 'ID', 'VAT');
        }
        $legal = $this->cac($party, 'PartyLegalEntity');
        $this->cbc($legal, 'RegistrationName', $p['name']);
        if (filled($p['licence'])) {
            $id = $this->cbc($legal, 'CompanyID', $p['licence']);
            $id->setAttribute('schemeAgencyID', 'TL'); // BTAE-15: trade licence
            if (filled($p['authority'])) {
                $id->setAttribute('schemeAgencyName', $p['authority']);
            }
        }
    }

    private function taxCategory(DOMElement $el, string $category, ?string $percent): void
    {
        $this->cbc($el, 'ID', $category);
        if ($percent !== null) {
            $this->cbc($el, 'Percent', $percent);
        }
        if ($category === 'O' && $el->localName === 'TaxCategory') {
            $this->cbc($el, 'TaxExemptionReason', 'Outside the scope of VAT');
        }
        $this->cbc($this->cac($el, 'TaxScheme'), 'ID', 'VAT');
    }

    private function amount(DOMElement $parent, string $name, int $fils): DOMElement
    {
        $el = $this->cbc($parent, $name, Money::decimal($fils));
        $el->setAttribute('currencyID', 'AED');

        return $el;
    }

    private function qty(float $q): string
    {
        return rtrim(rtrim(number_format($q, 2, '.', ''), '0'), '.');
    }

    private function cbc(DOMElement $parent, string $name, string $value): DOMElement
    {
        $el = $this->dom->createElementNS(self::NS['cbc'], 'cbc:'.$name);
        $el->appendChild($this->dom->createTextNode($value));
        $parent->appendChild($el);

        return $el;
    }

    private function cac(DOMElement $parent, string $name): DOMElement
    {
        $el = $this->dom->createElementNS(self::NS['cac'], 'cac:'.$name);
        $parent->appendChild($el);

        return $el;
    }
}
