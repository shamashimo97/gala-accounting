<?php

namespace App\Services\MasterData;

use App\Models\HostawayListing;
use App\Models\Property;
use Illuminate\Validation\ValidationException;

/** Manual mapping of Hostaway listings to properties. Unmapped listings block invoicing. */
class ListingMappingService
{
    /** Record a listing (the Hostaway sync does this in phase 3; it can also be added by hand). */
    public function register(int $hostawayListingId, string $name): HostawayListing
    {
        $listing = HostawayListing::firstOrNew(['hostaway_listing_id' => $hostawayListingId]);
        $listing->name = $name;
        $listing->save();

        return $listing;
    }

    public function map(HostawayListing $listing, Property $property): HostawayListing
    {
        if ($listing->internal_only) {
            throw ValidationException::withMessages(['property_id' => 'An internal-only listing cannot be mapped to a property.']);
        }

        $listing->update(['property_id' => $property->id, 'mapped_by' => auth()->id(), 'mapped_at' => now()]);

        return $listing;
    }

    public function unmap(HostawayListing $listing): HostawayListing
    {
        $listing->update(['property_id' => null, 'mapped_by' => null, 'mapped_at' => null]);

        return $listing;
    }

    /** Flag a listing as an internal log (never invoiced), or clear the flag. */
    public function setInternalOnly(HostawayListing $listing, bool $internalOnly, ?string $reason = null): HostawayListing
    {
        if ($internalOnly && $listing->property_id !== null) {
            throw ValidationException::withMessages(['internal_only' => 'Unmap the listing before flagging it internal-only.']);
        }
        if ($internalOnly && blank($reason)) {
            throw ValidationException::withMessages(['internal_only_reason' => 'Give a reason for flagging this listing internal-only.']);
        }

        $listing->update(['internal_only' => $internalOnly, 'internal_only_reason' => $internalOnly ? $reason : null]);

        return $listing;
    }
}
