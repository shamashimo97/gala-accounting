<?php

namespace App\Http\Controllers;

use App\Enums\AttachmentType;
use App\Enums\PropertyStatus;
use App\Models\HostawayListing;
use App\Models\Landlord;
use App\Models\Property;
use App\Services\MasterData\FeeAgreementService;
use App\Services\MasterData\MasterDataCompleteness;
use App\Services\MasterData\PropertyService;
use App\Support\Dubai;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PropertyController extends Controller
{
    public function index(Request $request, MasterDataCompleteness $completeness): View
    {
        $status = $request->query('status');
        $search = trim((string) $request->query('q'));

        $rows = $completeness->report()
            ->when($status, fn ($rows) => $rows->filter(fn ($row) => $row['property']->status->value === $status))
            ->when($search !== '', fn ($rows) => $rows->filter(fn ($row) => str_contains(
                mb_strtolower($row['property']->code.' '.$row['property']->official_name.' '.$row['property']->landlord->legal_name.' '.$row['property']->landlord->code),
                mb_strtolower($search),
            )));

        return view('properties.index', ['rows' => $rows, 'status' => $status, 'search' => $search, 'statuses' => PropertyStatus::cases()]);
    }

    /** Property ID list as CSV, to paste into expense sheets (one row per property). */
    public function exportIds()
    {
        $properties = Property::with(['landlord', 'listings'])->orderBy('code')->get();

        return response()->streamDownload(function () use ($properties) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Property ID', 'Official name', 'Building', 'Unit', 'Community', 'Hostaway listing(s)', 'Landlord code', 'Landlord', 'Status']);
            foreach ($properties as $p) {
                fputcsv($out, [$p->code, $p->official_name, $p->building, $p->unit_no, $p->community, $p->listings->pluck('name')->implode(' | '), $p->landlord->code, $p->landlord->legal_name, $p->status->label()]);
            }
            fclose($out);
        }, 'property-ids.csv', ['Content-Type' => 'text/csv']);
    }

    public function create(Request $request): View
    {
        return view('properties.form', [
            'property' => new Property(['landlord_id' => $request->integer('landlord_id') ?: null]),
            'landlords' => Landlord::orderBy('code')->get(),
        ]);
    }

    public function store(Request $request, PropertyService $properties): RedirectResponse
    {
        $property = $properties->save($request->only(array_keys($properties->rules())));

        return redirect()->route('properties.show', $property)->with('status', 'Property created.');
    }

    public function show(Property $property, MasterDataCompleteness $completeness, FeeAgreementService $fees): View
    {
        $property->load(['landlord', 'feeAgreements.confirmedBy', 'listings', 'statusHistory.changedBy', 'attachments.uploader']);

        return view('properties.show', [
            'property' => $property,
            'issues' => $completeness->forProperty($property),
            'currentAgreement' => $fees->inForceOn($property, Dubai::today()),
            'unmappedListings' => HostawayListing::unmapped()->orderBy('name')->get(),
            'statuses' => PropertyStatus::cases(),
            'attachmentTypes' => [AttachmentType::TitleDeed, AttachmentType::ManagementAgreement, AttachmentType::DtcmPermit, AttachmentType::Other],
        ]);
    }

    public function edit(Property $property): View
    {
        return view('properties.form', ['property' => $property, 'landlords' => Landlord::orderBy('code')->get()]);
    }

    public function update(Request $request, Property $property, PropertyService $properties): RedirectResponse
    {
        $properties->save($request->except(['landlord_id', 'status']), $property);

        return redirect()->route('properties.show', $property)->with('status', 'Property updated.');
    }

    public function status(Request $request, Property $property, PropertyService $properties): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(PropertyStatus::class)],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $properties->setStatus($property, PropertyStatus::from($data['status']), $data['effective_from'], $data['note'] ?? null);

        return back()->with('status', 'Status updated.');
    }
}
