<?php

namespace App\Http\Controllers;

use App\Enums\AttachmentType;
use App\Models\Landlord;
use App\Services\MasterData\LandlordService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LandlordController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        return view('landlords.index', [
            'search' => $search,
            'landlords' => Landlord::withCount('properties')
                ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('legal_name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")))
                ->orderBy('code')
                ->get(),
        ]);
    }

    public function create(): View
    {
        return view('landlords.form', ['landlord' => new Landlord]);
    }

    public function store(Request $request, LandlordService $landlords): RedirectResponse
    {
        $landlord = $landlords->save($request->only(array_keys($landlords->rules())));

        return redirect()->route('landlords.show', $landlord)->with('status', "Landlord {$landlord->code} created.");
    }

    public function show(Landlord $landlord): View
    {
        return view('landlords.show', [
            'landlord' => $landlord->load(['properties.listings', 'attachments.uploader']),
            'attachmentTypes' => [AttachmentType::LandlordId, AttachmentType::TradeLicence, AttachmentType::ManagementAgreement, AttachmentType::Other],
        ]);
    }

    public function edit(Landlord $landlord): View
    {
        return view('landlords.form', ['landlord' => $landlord]);
    }

    public function update(Request $request, Landlord $landlord, LandlordService $landlords): RedirectResponse
    {
        $input = $request->only(array_keys($landlords->rules()));

        // An empty ID reference on the edit form means "keep the stored one" (it is never shown back).
        if (blank($input['id_document_ref'] ?? null)) {
            unset($input['id_document_ref']);
        }

        $landlords->save($input, $landlord);

        return redirect()->route('landlords.show', $landlord)->with('status', 'Landlord updated.');
    }
}
