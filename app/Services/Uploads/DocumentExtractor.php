<?php

namespace App\Services\Uploads;

use App\Models\Company;
use App\Models\McpUpload;
use App\Services\Ai\StructuredAi;
use App\Services\Settings;
use App\Support\Money;
use Carbon\Carbon;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Proposes fields from an uploaded document. Nothing is saved from here: the caller checks the
 * proposal and applies it. Text in the file is read with simple patterns; when the setting
 * document_ai_enabled is on (and an API key is set) the file is read by the Anthropic API instead.
 */
class DocumentExtractor
{
    private const INVOICE_FIELDS = ['supplier_name', 'supplier_trn', 'supplier_country', 'invoice_no', 'invoice_date', 'currency', 'net', 'vat', 'gross', 'description', 'property_hint'];

    private const DEED_FIELDS = ['deed_no', 'owner_names', 'plot_no', 'unit_no', 'building', 'community', 'area_sqft'];

    public function __construct(private Settings $settings, private StructuredAi $ai) {}

    public function aiEnabled(): bool
    {
        return (bool) $this->settings->get('document_ai_enabled') && $this->ai->configured();
    }

    /** @return array{method: string, fields: array<string, array{value: mixed, confidence: float}>, text_excerpt: ?string} */
    public function extract(McpUpload $upload): array
    {
        $kind = $upload->purpose === 'title_deed' ? 'title_deed' : 'invoice';
        $text = $this->text($upload);

        if ($this->aiEnabled() && in_array($upload->extension(), ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
            $fields = $this->withAi($upload, $kind, $text);
            if ($fields !== null) {
                return ['method' => 'ai', 'fields' => $fields, 'text_excerpt' => $text === '' ? null : mb_substr($text, 0, 1500)];
            }
        }

        return [
            'method' => $text === '' ? 'none' : 'text_patterns',
            'fields' => $text === '' ? [] : ($kind === 'title_deed' ? $this->deedPatterns($text) : $this->invoicePatterns($text)),
            'text_excerpt' => $text === '' ? null : mb_substr($text, 0, 1500),
        ];
    }

    public function text(McpUpload $upload): string
    {
        try {
            return match ($upload->extension()) {
                'pdf' => trim((new Parser)->parseFile($upload->absolutePath())->getText()),
                'txt', 'csv', 'eml', 'xml' => trim((string) file_get_contents($upload->absolutePath(), length: 200000)),
                default => '',
            };
        } catch (Throwable) {
            return '';
        }
    }

    /** @return array<string, array{value: mixed, confidence: float}> */
    public function invoicePatterns(string $text): array
    {
        $fields = [];
        $own = Company::current()->trn;

        preg_match_all('/\b(1\d{14})\b/', $text, $trns);
        $trn = collect($trns[1] ?? [])->first(fn ($t) => $t !== $own);
        if ($trn) {
            $fields['supplier_trn'] = ['value' => $trn, 'confidence' => 0.7];
        }

        if (preg_match('/(?:tax\s+invoice|invoice)\s*(?:no\.?|number|#)\s*[:\-]?\s*([A-Z0-9][A-Z0-9\-\/]{1,40})/i', $text, $m)) {
            $fields['invoice_no'] = ['value' => $m[1], 'confidence' => 0.6];
        }

        if ($date = $this->firstDate($text)) {
            $fields['invoice_date'] = ['value' => $date, 'confidence' => 0.4];
        }

        $vat = $this->amountAfter($text, '(?:vat|tax)\s*(?:@\s*5\s*%|5\s*%|amount)?');
        $gross = $this->amountAfter($text, '(?:grand\s+total|total\s+amount|amount\s+due|total\s+due|total\s+incl[a-z.]*\s+vat|total)');
        if ($gross !== null) {
            $fields['gross'] = ['value' => $gross, 'confidence' => 0.5];
        }
        if ($vat !== null && ($gross === null || Money::fils($vat) < Money::fils($gross))) {
            $fields['vat'] = ['value' => $vat, 'confidence' => 0.5];
            if ($gross !== null) {
                $fields['net'] = ['value' => Money::decimal(Money::fils($gross) - Money::fils($vat)), 'confidence' => 0.4];
            }
        }

        if (preg_match('/\b(AED|USD|EUR|GBP)\b/', $text, $m)) {
            $fields['currency'] = ['value' => $m[1], 'confidence' => 0.6];
        }

        $first = trim((string) strtok($text, "\n"));
        if ($first !== '') {
            $fields['supplier_name'] = ['value' => mb_substr($first, 0, 120), 'confidence' => 0.2];
        }

        return $fields;
    }

    /** @return array<string, array{value: mixed, confidence: float}> */
    public function deedPatterns(string $text): array
    {
        $fields = [];
        $patterns = [
            'deed_no' => '/(?:title\s+deed|certificate)\s*(?:no\.?|number)\s*[:\-]?\s*([A-Z0-9\-\/]+)/i',
            'plot_no' => '/plot\s*(?:no\.?|number)\s*[:\-]?\s*([A-Z0-9\-\/]+)/i',
            'unit_no' => '/(?:unit|property|flat)\s*(?:no\.?|number)\s*[:\-]?\s*([A-Z0-9\-\/]+)/i',
            'building' => '/building\s*(?:name)?\s*[:\-]\s*([^\n]{2,80})/i',
            'community' => '/(?:community|area)\s*[:\-]\s*([^\n]{2,80})/i',
            'area_sqft' => '/([\d,]+(?:\.\d+)?)\s*(?:sq\.?\s*ft|square\s+feet)/i',
        ];
        foreach ($patterns as $key => $pattern) {
            if (preg_match($pattern, $text, $m)) {
                $fields[$key] = ['value' => trim(str_replace(',', '', $m[1])), 'confidence' => 0.4];
            }
        }

        return $fields;
    }

    private function withAi(McpUpload $upload, string $kind, string $text): ?array
    {
        $names = $kind === 'title_deed' ? self::DEED_FIELDS : self::INVOICE_FIELDS;
        $properties = [];
        foreach ($names as $name) {
            $properties[$name] = ['type' => 'object', 'properties' => [
                'value' => ['type' => ['string', 'null'], 'description' => $this->hint($name)],
                'confidence' => ['type' => 'number', 'description' => '0 to 1'],
            ], 'required' => ['value', 'confidence'], 'additionalProperties' => false];
        }
        $schema = ['type' => 'object', 'properties' => $properties, 'required' => $names, 'additionalProperties' => false];

        $bytes = (string) file_get_contents($upload->absolutePath());
        $block = $upload->extension() === 'pdf'
            ? ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode($bytes)]]
            : ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $upload->mime ?: 'image/jpeg', 'data' => base64_encode($bytes)]];

        $instruction = $kind === 'title_deed'
            ? 'This is a Dubai title deed. Copy out the fields exactly as printed. Use null for anything not shown; never guess.'
            : 'This is a supplier\'s invoice to Gala Guests Vacation Homes (Dubai). Copy out the fields exactly as printed. '
                .'The supplier is the issuer, not Gala Guests. Amounts are decimals with two places and no thousands separators. '
                .'Use null for anything not shown; never guess.';

        $data = $this->ai->ask([$block, ['type' => 'text', 'text' => $instruction]], $schema, 'medium', 'Document AI');
        if ($data === null) {
            return null;
        }

        $fields = [];
        foreach ($names as $name) {
            $value = $data[$name]['value'] ?? null;
            if ($value !== null && $value !== '') {
                $fields[$name] = ['value' => mb_substr((string) $value, 0, 255), 'confidence' => max(0.0, min(1.0, (float) ($data[$name]['confidence'] ?? 0)))];
            }
        }

        return $fields;
    }

    private function hint(string $name): string
    {
        return match ($name) {
            'supplier_trn' => '15-digit UAE TRN of the supplier',
            'invoice_date' => 'YYYY-MM-DD',
            'net', 'vat', 'gross', 'area_sqft' => 'Decimal, e.g. 1234.50',
            'currency' => 'ISO code, e.g. AED',
            'supplier_country' => 'ISO 2-letter code',
            'property_hint' => 'Building / unit the invoice is for, if shown',
            default => '',
        };
    }

    private function firstDate(string $text): ?string
    {
        $formats = [
            '/\b(\d{4}-\d{2}-\d{2})\b/' => 'Y-m-d',
            '/\b(\d{1,2}\/\d{1,2}\/\d{4})\b/' => 'd/m/Y',
            '/\b(\d{1,2}-[A-Za-z]{3}-\d{4})\b/' => 'd-M-Y',
            '/\b(\d{1,2}\s+[A-Za-z]{3,9}\s+\d{4})\b/' => null,
        ];
        foreach ($formats as $pattern => $format) {
            if (preg_match($pattern, $text, $m)) {
                try {
                    return ($format ? Carbon::createFromFormat($format, $m[1]) : Carbon::parse($m[1]))->toDateString();
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    private function amountAfter(string $text, string $label): ?string
    {
        if (preg_match_all('/'.$label.'[^\d\n]{0,25}([\d,]+\.\d{2})/i', $text, $m) && $m[1] !== []) {
            return str_replace(',', '', end($m[1]));
        }

        return null;
    }
}
