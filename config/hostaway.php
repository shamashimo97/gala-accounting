<?php

return [

    'base_url' => env('HOSTAWAY_BASE_URL', 'https://api.hostaway.com/v1'),
    'account_id' => env('HOSTAWAY_ACCOUNT_ID'),
    'client_secret' => env('HOSTAWAY_CLIENT_SECRET'),

    // Hostaway calls our webhook with HTTP basic auth. Both must be set or the endpoint refuses every call.
    'webhook_user' => env('HOSTAWAY_WEBHOOK_USER'),
    'webhook_password' => env('HOSTAWAY_WEBHOOK_PASSWORD'),

    'page_size' => 100,
    'timeout' => 30,

    // Daily sync window, by check-in date, relative to today (Dubai).
    'sync_days_back' => 120,
    'sync_days_forward' => 365,

    // Hostaway statuses that are real bookings. Everything else (inquiries, declined, expired…) is
    // stored and snapshotted but never invoiced and never checked.
    'statuses' => [
        'confirmed' => ['new', 'modified'],
        'cancelled' => ['cancelled'],
        'owner_stay' => ['ownerStay'],
    ],

    // Fields that change without the booking changing (guest messages, stars, portal links). They are
    // kept in the stored snapshot but left out of the hash, so they do not create new snapshots.
    'volatile_fields' => [
        'latestActivityOn', 'guestAuthHash', 'guestPortalUrl', 'isStarred', 'isArchived', 'isPinned',
        'hasUnreadConversationMessages', 'conversationId', 'guestPicture', 'remainingBalance',
    ],

    // A change to any of these (or to any finance field) is "material": the pro forma must be
    // regenerated before conversion, or a discrepancy raised after it (phase 4).
    'material_fields' => [
        'status', 'arrivalDate', 'departureDate', 'nights', 'listingMapId', 'channelId', 'channelName',
        'guestName', 'numberOfGuests', 'currency', 'totalPrice', 'taxAmount', 'cleaningFee',
        'channelCommissionAmount', 'securityDepositFee', 'cancellationDate', 'airbnbExpectedPayoutAmount',
    ],

    // Reservation-level fields that carry the channel's own payout figure, checked in this order
    // after any finance field mapped to expected_payout_from_channel.
    'payout_fields' => ['airbnbExpectedPayoutAmount'],

];
