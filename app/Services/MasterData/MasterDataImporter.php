<?php

namespace App\Services\MasterData;

use App\Models\FeeAgreement;
use App\Models\HostawayListing;
use App\Models\Landlord;
use App\Models\Property;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Bulk load of landlords, properties, fee agreements and listing mappings from one flat CSV
 * (one row per property). Goes through the same services as the UI, so the same validation applies.
 *
 * preview() runs the whole import inside a transaction and rolls it back; commit() runs it for real
 * and is all-or-nothing. Imported fee agreements are left unconfirmed until a human confirms them.
 */
class MasterDataImporter
{
    public const COLUMNS = [
        'landlord_code', 'landlord_legal_name', 'landlord_type', 'landlord_email', 'landlord_phone',
        'vat_registered', 'trn',
        'official_name', 'building', 'unit_no', 'community', 'title_deed_no', 'plot_no', 'size_sqft',
        'bedrooms', 'property_type', 'dtcm_permit_no', 'invoice_address_override', 'property_status',
        'hostaway_listing_ids',
        'fee_percent', 'fee_basis', 'vat_mode', 'fee_valid_from',
    ];

    public function __construct(
        private LandlordService $landlords,
        private PropertyService $properties,
        private FeeAgreementService $fees,
        private ListingMappingService $listings,
    ) {}

    public function template(): string
    {
        $example = [
            '', 'Example Owner LLC', 'company', 'owner@example.com', '', 'yes', '100000000000003',
            'Urban Oasis 1007', 'Urban Oasis', '1007', 'Business Bay', 'TD-000000', '', '850', '1', 'apartment', 'DTCM-000000', '', 'active',
            '419948',
            '20', 'net_of_ota_and_pass_through', 'exclusive', '2026-10-01',
        ];

        return implode(',', self::COLUMNS)."\r\n".implode(',', $example)."\r\n";
    }

    /** @return array{rows: list<array<string, mixed>>, errors: int, committed: bool} */
    public function preview(string $path): array
    {
        return $this->run($path, commit: false);
    }

    /** @return array{rows: list<array<string, mixed>>, errors: int, committed: bool} */
    public function commit(string $path): array
    {
        return $this->run($path, commit: true);
    }

    private function run(string $path, bool $commit): array
    {
        $records = $this->read($path);

        DB::beginTransaction();

        try {
            $rows = [];
            $errors = 0;

            foreach ($records as $line => $record) {
                // Each row gets a savepoint so one bad row does not hide the errors in the others.
                DB::beginTransaction();

                try {
                    $rows[] = ['line' => $line, 'errors' => []] + $this->importRow($record);
                    DB::commit();
                } catch (ValidationException $e) {
                    DB::rollBack();
                    $errors++;
                    $rows[] = [
                        'line' => $line,
                        'landlord' => $record['landlord_legal_name'] ?: $record['landlord_code'],
                        'property' => $record['official_name'],
                        'actions' => [],
                        'errors' => collect($e->errors())->flatten()->all(),
                    ];
                }
            }

            if ($commit && $errors === 0) {
                DB::commit();

                return ['rows' => $rows, 'errors' => 0, 'committed' => true];
            }

            DB::rollBack();

            return ['rows' => $rows, 'errors' => $errors, 'committed' => false];
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }
    }

    /**
     * @param  array<string, string>  $r
     * @return array{landlord: string, property: string, actions: list<string>}
     */
    private function importRow(array $r): array
    {
        $actions = [];

        // Landlord: match by code, otherwise by exact legal name.
        $landlord = $r['landlord_code'] !== ''
            ? Landlord::where('code', strtoupper($r['landlord_code']))->first()
            : Landlord::whereRaw('LOWER(legal_name) = ?', [mb_strtolower($r['landlord_legal_name'])])->first();

        if ($r['landlord_code'] !== '' && $landlord === null && $r['landlord_legal_name'] === '') {
            throw ValidationException::withMessages(['landlord_code' => "Landlord {$r['landlord_code']} does not exist."]);
        }

        $landlordInput = $this->filled([
            'code' => $landlord ? null : strtoupper($r['landlord_code']),
            'legal_name' => $r['landlord_legal_name'],
            'type' => strtolower($r['landlord_type']),
            'email' => $r['landlord_email'],
            'phone' => $r['landlord_phone'],
            'vat_registered' => $this->boolean($r['vat_registered'], 'vat_registered'),
            'trn' => $r['trn'],
        ]);

        if ($landlord === null) {
            $landlord = $this->landlords->save($landlordInput);
            $actions[] = "Create landlord {$landlord->code}";
        } elseif ($landlordInput !== []) {
            $landlord = $this->landlords->save($landlordInput, $landlord);
            $actions[] = $landlord->wasChanged() ? "Update landlord {$landlord->code}" : "Landlord {$landlord->code} unchanged";
        }

        // Property: match by title deed number, otherwise by building + unit within the landlord.
        $property = null;
        if ($r['title_deed_no'] !== '') {
            $property = Property::where('title_deed_no', $r['title_deed_no'])->first();
        }
        if ($property === null && $r['building'] !== '' && $r['unit_no'] !== '') {
            $property = Property::where('landlord_id', $landlord->id)
                ->whereRaw('LOWER(building) = ?', [mb_strtolower($r['building'])])
                ->whereRaw('LOWER(unit_no) = ?', [mb_strtolower($r['unit_no'])])
                ->first();
        }

        if ($property !== null && $property->landlord_id !== $landlord->id) {
            throw ValidationException::withMessages(['title_deed_no' => "{$property->official_name} already belongs to another landlord ({$property->landlord->code})."]);
        }

        $propertyInput = $this->filled([
            'official_name' => $r['official_name'],
            'building' => $r['building'],
            'unit_no' => $r['unit_no'],
            'community' => $r['community'],
            'title_deed_no' => $r['title_deed_no'],
            'plot_no' => $r['plot_no'],
            'size_sqft' => $r['size_sqft'],
            'bedrooms' => $r['bedrooms'],
            'property_type' => strtolower($r['property_type']),
            'dtcm_permit_no' => $r['dtcm_permit_no'],
            'invoice_address_override' => $r['invoice_address_override'],
        ]);

        if ($property === null) {
            $property = $this->properties->save($propertyInput + $this->filled([
                'landlord_id' => $landlord->id,
                'status' => strtolower($r['property_status']),
            ]));
            $actions[] = "Create property {$property->official_name}";
        } else {
            $property = $this->properties->save($propertyInput, $property);
            $actions[] = $property->wasChanged() ? "Update property {$property->official_name}" : "Property {$property->official_name} unchanged";
        }

        // Listings
        foreach (array_filter(array_map('trim', preg_split('/[;|]/', $r['hostaway_listing_ids']))) as $listingId) {
            if (! ctype_digit($listingId)) {
                throw ValidationException::withMessages(['hostaway_listing_ids' => "Hostaway listing ID \"{$listingId}\" is not a number."]);
            }

            $listing = HostawayListing::where('hostaway_listing_id', (int) $listingId)->first()
                ?? $this->listings->register((int) $listingId, $property->official_name);

            if ($listing->property_id === $property->id) {
                continue;
            }
            if ($listing->property_id !== null) {
                throw ValidationException::withMessages(['hostaway_listing_ids' => "Hostaway listing {$listingId} is already mapped to another property."]);
            }

            $this->listings->map($listing, $property);
            $actions[] = "Map listing {$listingId}";
        }

        // Fee agreement (left unconfirmed)
        if ($r['fee_percent'] !== '') {
            $input = $this->filled([
                'fee_percent' => $r['fee_percent'],
                'fee_basis' => strtolower($r['fee_basis']),
                'vat_mode' => strtolower($r['vat_mode']),
                'valid_from' => $r['fee_valid_from'],
            ]);

            $current = isset($input['valid_from']) ? $this->fees->inForceOn($property, $input['valid_from']) : null;

            if ($current && $this->sameTerms($current, $input)) {
                $actions[] = 'Fee agreement unchanged';
            } else {
                $agreement = $this->fees->set($property, $input, confirmedBy: null, source: 'import');
                $actions[] = "Add fee agreement {$agreement->fee_percent}% from {$agreement->valid_from->format('Y-m-d')} (needs confirmation)";
            }
        }

        return ['landlord' => "{$landlord->code} {$landlord->legal_name}", 'property' => $property->official_name, 'actions' => $actions];
    }

    /** @param array<string, mixed> $input */
    private function sameTerms(FeeAgreement $agreement, array $input): bool
    {
        return (float) $agreement->fee_percent === (float) ($input['fee_percent'] ?? 0)
            && $agreement->vat_mode->value === ($input['vat_mode'] ?? null)
            && (! isset($input['fee_basis']) || $agreement->fee_basis->value === $input['fee_basis']);
    }

    /**
     * @return array<int, array<string, string>> keyed by CSV line number
     */
    private function read(string $path): array
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new RuntimeException('The import file could not be read.');
        }

        $header = fgetcsv($handle, null, ',', '"', '');

        if ($header === false || $header === [null]) {
            throw ValidationException::withMessages(['file' => 'The file is empty.']);
        }

        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
        $unknown = array_diff($header, self::COLUMNS);

        if ($unknown !== []) {
            throw ValidationException::withMessages(['file' => 'Unknown column(s): '.implode(', ', $unknown).'. Download the template for the expected columns.']);
        }
        if (! in_array('official_name', $header, true)) {
            throw ValidationException::withMessages(['file' => 'The official_name column is required.']);
        }

        $records = [];
        $line = 1;

        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $line++;

            if ($row === [null] || trim(implode('', $row)) === '') {
                continue;
            }

            $record = array_fill_keys(self::COLUMNS, '');
            foreach ($header as $index => $column) {
                $record[$column] = trim((string) ($row[$index] ?? ''));
            }
            $records[$line] = $record;
        }

        fclose($handle);

        if ($records === []) {
            throw ValidationException::withMessages(['file' => 'The file has no data rows.']);
        }
        if (count($records) > 2000) {
            throw ValidationException::withMessages(['file' => 'Import at most 2,000 rows at a time.']);
        }

        return $records;
    }

    /** Drop empty values so a blank CSV cell never overwrites existing data. */
    private function filled(array $values): array
    {
        return array_filter($values, fn ($value) => $value !== '' && $value !== null);
    }

    private function boolean(string $value, string $field): ?bool
    {
        return match (strtolower($value)) {
            '' => null,
            'yes', 'y', 'true', '1' => true,
            'no', 'n', 'false', '0' => false,
            default => throw ValidationException::withMessages([$field => "{$field} must be yes or no."]),
        };
    }
}
