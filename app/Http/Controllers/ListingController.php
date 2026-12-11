<?php

namespace App\Http\Controllers;

use App\Models\HostawayListing;
use App\Models\Property;
use App\Services\MasterData\ListingMappingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ListingController extends Controller
{
    public function index(): View
    {
        return view('listings.index', [
            // Unmapped first, then internal-only, then mapped.
            'listings' => HostawayListing::with('property.landlord')->get()
                ->sortBy(fn (HostawayListing $l) => [$l->property_id !== null ? 2 : ($l->internal_only ? 1 : 0), mb_strtolower($l->name)])
                ->values(),
            'properties' => Property::with('landlord')->orderBy('official_name')->get(),
        ]);
    }

    public function store(Request $request, ListingMappingService $listings): RedirectResponse
    {
        $data = $request->validate([
            'hostaway_listing_id' => ['required', 'integer', 'min:1', Rule::unique('hostaway_listings', 'hostaway_listing_id')],
            'name' => ['required', 'string', 'max:255'],
        ]);

        $listings->register((int) $data['hostaway_listing_id'], $data['name']);

        return back()->with('status', 'Listing added.');
    }

    public function map(Request $request, HostawayListing $listing, ListingMappingService $listings): RedirectResponse
    {
        $data = $request->validate(['property_id' => ['required', 'integer', Rule::exists('properties', 'id')]]);

        $listings->map($listing, Property::findOrFail($data['property_id']));

        return back()->with('status', "Listing {$listing->hostaway_listing_id} mapped.");
    }

    public function unmap(HostawayListing $listing, ListingMappingService $listings): RedirectResponse
    {
        $listings->unmap($listing);

        return back()->with('status', "Listing {$listing->hostaway_listing_id} unmapped.");
    }

    public function internalOnly(Request $request, HostawayListing $listing, ListingMappingService $listings): RedirectResponse
    {
        $data = $request->validate([
            'internal_only' => ['required', 'boolean'],
            'internal_only_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $listings->setInternalOnly($listing, (bool) $data['internal_only'], $data['internal_only_reason'] ?? null);

        return back()->with('status', "Listing {$listing->hostaway_listing_id} updated.");
    }
}
