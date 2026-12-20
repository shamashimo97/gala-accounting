<?php

return [

    /*
    | Timestamps are stored in UTC. Dates of supply, invoice dates, period
    | boundaries and everything shown to users are Dubai calendar dates.
    */
    'timezone' => 'Asia/Dubai',

    'invitation_expiry_days' => 7,

    // Owner balances on the statements are carried from this month (the accounting period in scope).
    'owner_balance_from' => env('GALA_OWNER_BALANCE_FROM', '2026-10'),

    // Financial statements: month the financial year starts (1 = January).
    'financial_year_start_month' => (int) env('GALA_FY_START_MONTH', 1),

    // UAE e-invoicing (PINT AE). "none" until an ASP is appointed; "outbox" writes files for the ASP to collect.
    'einvoicing' => [
        'connector' => env('GALA_EINVOICE_CONNECTOR', 'none'),
    ],

    /*
    | Two-factor authentication. Off by default: everyone signs in with email
    | and password, and anyone may still turn 2FA on for their own account on
    | the Security page. Set GALA_REQUIRE_2FA=true to force every role that can
    | write to set it up again (see DECISIONS.md, "2FA made optional").
    */
    'require_two_factor' => (bool) env('GALA_REQUIRE_2FA', false),

    /*
    | Configurable compliance switches (section 11 of the build brief).
    | These are defaults only: the live value is whatever a super admin has
    | saved in the settings table. Confirm each with the tax agent before
    | go-live.
    */
    'settings' => [
        'date_of_supply_rule' => [
            'label' => 'Date of supply rule',
            'help' => 'Which date counts as the date of supply for a reservation.',
            'type' => 'enum',
            'options' => ['check_in' => 'Check-in date', 'payment_received' => 'Payment received', 'check_out' => 'Check-out date'],
            'default' => 'check_in',
        ],
        'conversion_offset_days' => [
            'label' => 'Conversion offset (days)',
            'help' => 'A pro forma converts to a tax invoice this many days after the date of supply.',
            'type' => 'int',
            'min' => 0,
            'max' => 90,
            'default' => 14,
        ],
        'serial_scheme_gala' => [
            'label' => 'Gala fee invoice numbering',
            'help' => 'How Gala Guests\' own management fee invoices are numbered.',
            'type' => 'enum',
            'options' => ['per_landlord_with_master_register' => 'Per landlord, with Gala master register', 'global' => 'Single global sequence'],
            'default' => 'per_landlord_with_master_register',
        ],
        'long_stay_invoicing' => [
            'label' => 'Long-stay invoicing',
            'help' => 'How stays at or above the long-stay threshold are invoiced.',
            'type' => 'enum',
            'options' => ['periodic_monthly' => 'Periodic, per calendar month', 'single' => 'Single invoice for the whole stay'],
            'default' => 'periodic_monthly',
        ],
        'long_stay_threshold_nights' => [
            'label' => 'Long-stay threshold (nights)',
            'help' => 'Stays of this many nights or more follow the long-stay invoicing rule.',
            'type' => 'int',
            'min' => 1,
            'max' => 365,
            'default' => 30,
        ],
        'guest_vat_rule' => [
            'label' => 'Guest invoice VAT (VAT-registered landlords)',
            'help' => 'How VAT on a guest invoice is worked out from the Hostaway amounts. Tourism Dirham and municipality fees never carry VAT. Confirm with the tax agent.',
            'type' => 'enum',
            'options' => [
                'hostaway_line_else_inclusive' => 'Use Hostaway\'s VAT line; if there is none, prices include VAT',
                'hostaway_line_only' => 'Use Hostaway\'s VAT line only; block if there is none',
                'hold' => 'Hold: do not invoice registered landlords yet',
            ],
            'default' => 'hostaway_line_else_inclusive',
        ],
        'fee_base_guest_vat' => [
            'label' => 'Management fee base and guest VAT',
            'help' => 'Whether VAT collected from the guest (registered landlords only) is part of the amount the management fee is calculated on.',
            'type' => 'enum',
            'options' => ['exclude' => 'Exclude guest VAT from the fee base', 'include' => 'Include guest VAT in the fee base'],
            'default' => 'exclude',
        ],
        'cleaning_fee_treatment' => [
            'label' => 'Cleaning fee in the ledger',
            'help' => 'The guest\'s cleaning fee is always the landlord\'s revenue first. This decides whether Gala Guests then recovers it from client money at conversion (no VAT, no invoice line) or the landlord keeps it. Confirm with the tax agent.',
            'type' => 'enum',
            'options' => ['gala_recovers' => 'Gala Guests recovers the cleaning fee', 'landlord_keeps' => 'The landlord keeps the cleaning fee'],
            'default' => 'gala_recovers',
        ],
        'booking_fee_vat_percent' => [
            'label' => 'VAT Booking.com adds to its fees (%)',
            'help' => 'Booking.com charges VAT on its commission and payment fee and keeps it from the payout; Hostaway has no field for it. It is added as a channel charge the owner bears, before the management fee (accountant payout master, Oct 2026). Set 0 to stop.',
            'type' => 'percent',
            'default' => '5.00',
        ],
        'expedia_commission_percent' => [
            'label' => 'Expedia commission (% of the room rate)',
            'help' => 'Hostaway gives no commission field for Expedia. Expedia keeps this percentage of the base rate (not cleaning or taxes); it is added as the channel commission so the payout and the management fee base match the Expedia remittance. Accountant payout master, Oct 2026: 23.5%. Set 0 to stop.',
            'type' => 'percent',
            'default' => '23.50',
        ],
        'expedia_uplift_treatment' => [
            'label' => 'Expedia 12% on top of the booking',
            'help' => 'Expedia charges the guest 12% on top of rent, cleaning and Tourism Dirham, with no breakdown of what it is. Until this is answered those bookings do not tie and stay on pro forma. Question for the accountant.',
            'type' => 'enum',
            'options' => [
                'hold' => 'Hold: keep Expedia bookings on pro forma',
                'vat_and_municipality' => '5% VAT plus 7% municipality fee',
                'accommodation' => 'Part of the rent (no tax in it)',
            ],
            'default' => 'vat_and_municipality',
        ],
        'unregistered_vat_collected' => [
            'label' => 'VAT a channel collected for an owner who is not VAT-registered',
            'help' => 'Booking.com (and Expedia, once its 12% is split) charges guests 5% VAT even where the owner is not VAT-registered. Question for the accountant.',
            'type' => 'enum',
            'options' => [
                'hold' => 'Hold: keep those bookings on pro forma',
                'owner_rent' => 'Goes to the owner as part of the rent (invoice without VAT)',
                'gala_declares' => 'Gala Guests declares it as output VAT (needs a small build first; bookings stay on hold)',
            ],
            'default' => 'hold',
        ],
        'fee_basis_default' => [
            'label' => 'Default management fee basis',
            'help' => 'Used when a fee agreement does not choose its own basis.',
            'type' => 'enum',
            'options' => [
                'net_of_ota_and_pass_through' => 'Revenue less OTA charges, cleaning and government fees',
                'gross_guest_paid' => 'Gross guest paid',
                'accommodation_only' => 'Accommodation only',
                'net_payout' => 'Net payout from channel',
            ],
            'default' => 'net_of_ota_and_pass_through',
        ],
        'vat_rate' => [
            'label' => 'VAT rate (%)',
            'help' => 'Standard UAE VAT rate applied to the management fee.',
            'type' => 'percent',
            'default' => '5.00',
        ],
        'vat_stagger' => [
            'label' => 'VAT quarters (Gala Guests)',
            'help' => 'Which months make up Gala Guests\' VAT quarters, as assigned by the FTA. The return and payment are due by the 28th day after the quarter ends.',
            'type' => 'enum',
            'options' => ['jan_mar' => 'Jan–Mar, Apr–Jun, Jul–Sep, Oct–Dec', 'feb_apr' => 'Feb–Apr, May–Jul, Aug–Oct, Nov–Jan', 'mar_may' => 'Mar–May, Jun–Aug, Sep–Nov, Dec–Feb'],
            'default' => 'jan_mar',
        ],
        'input_vat_claim_rule' => [
            'label' => 'Which return input VAT may be claimed in',
            'help' => 'FTA rule: input VAT is recovered in the return for the period the tax invoice was received, or the next one. Later than that needs a voluntary disclosure.',
            'type' => 'enum',
            'options' => [
                'fta_window' => 'The period the invoice was received or the next one (FTA rule); older ones need a voluntary disclosure',
                'any_later_open' => 'Any later open period (warning shown: the FTA may refuse a late claim)',
                'posting_period' => 'Always the period the expense is posted in',
            ],
            'default' => 'fta_window',
        ],
        'vat_first_return_in_app' => [
            'label' => 'First VAT return prepared in this system',
            'help' => 'Earlier returns were filed outside this system: nothing can be claimed in them here, so an older invoice is claimed in the first open period it may still go in.',
            'type' => 'enum',
            'options' => ['2026-Q4' => 'Oct–Dec 2026', '2027-Q1' => 'Jan–Mar 2027', '2027-Q2' => 'Apr–Jun 2027'],
            'default' => '2026-Q4',
        ],
        'vat_threshold_mandatory' => [
            'label' => 'Mandatory VAT registration threshold (AED)',
            'help' => 'Taxable supplies over 12 months above which a landlord must register for VAT. Used by the threshold monitor.',
            'type' => 'money',
            'default' => '375000.00',
        ],
        'vat_threshold_voluntary' => [
            'label' => 'Voluntary VAT registration threshold (AED)',
            'help' => 'Taxable supplies over 12 months above which a landlord may register for VAT.',
            'type' => 'money',
            'default' => '187500.00',
        ],
        'payout_tolerance' => [
            'label' => 'Channel payout tolerance (AED)',
            'help' => 'A channel payout within this amount of the expected payout counts as paid in full.',
            'type' => 'money',
            'default' => '1.00',
        ],
        'bank_cycle_1_end' => [
            'label' => 'Bank cycle 1 ends on day',
            'help' => 'Statements are uploaded three times a month. The first cycle runs from the 1st to this day.',
            'type' => 'int', 'min' => 1, 'max' => 26, 'default' => 10,
        ],
        'bank_cycle_2_end' => [
            'label' => 'Bank cycle 2 ends on day',
            'help' => 'The second cycle ends on this day; the third runs to the end of the month.',
            'type' => 'int', 'min' => 2, 'max' => 27, 'default' => 20,
        ],
        'bank_upload_grace_days' => [
            'label' => 'Bank statement upload grace (days)',
            'help' => 'A cycle with no statement this many days after it ended is shown as overdue.',
            'type' => 'int', 'min' => 0, 'max' => 30, 'default' => 3,
        ],
        'bank_match_days' => [
            'label' => 'Bank matching date window (days)',
            'help' => 'A bank line can match an expected movement this many days either side of its expected date.',
            'type' => 'int', 'min' => 0, 'max' => 60, 'default' => 7,
        ],
        'bank_match_tolerance_amount' => [
            'label' => 'Bank matching amount tolerance (AED)',
            'help' => 'A bank line within this amount of the expected amount is offered as a match. The difference is always shown as a variance.',
            'type' => 'money', 'default' => '1.00',
        ],
        'bank_match_tolerance_percent' => [
            'label' => 'Bank matching amount tolerance (%)',
            'help' => 'Or within this percentage of the expected amount, whichever is larger.',
            'type' => 'percent', 'default' => '0.50',
        ],
        'bank_auto_confidence' => [
            'label' => 'Auto-match confidence (%)',
            'help' => 'A suggestion at or above this confidence is pre-selected for bulk confirmation. Nothing is posted until a person confirms.',
            'type' => 'int', 'min' => 50, 'max' => 100, 'default' => 95,
        ],
        'bank_ai_enabled' => [
            'label' => 'AI help for bank statements',
            'help' => 'Reads PDF statements that cannot be read as text and suggests matches. Sends statement lines to the Anthropic API. Needs ANTHROPIC_API_KEY in .env.',
            'type' => 'bool', 'default' => false,
        ],
        'document_ai_enabled' => [
            'label' => 'AI reading of uploaded documents (MCP)',
            'help' => 'When on, extract_document sends the uploaded supplier invoice, title deed or other document to the Anthropic API to read its fields. Off: only the text in the file is read. Needs ANTHROPIC_API_KEY in .env.',
            'type' => 'bool', 'default' => false,
        ],
        'missing_money_days' => [
            'label' => 'Missing money after (days)',
            'help' => 'An expected receipt this many days past its expected date is listed as missing money.',
            'type' => 'int', 'min' => 1, 'max' => 120, 'default' => 10,
        ],
        'missing_money_days_expedia' => [
            'label' => 'Missing money after (days), Expedia',
            'help' => 'Expedia pays later than the other channels.',
            'type' => 'int', 'min' => 1, 'max' => 120, 'default' => 35,
        ],
        'einvoicing_enabled' => [
            'label' => 'E-invoicing (ASP integration)',
            'help' => 'Send invoices through an Accredited Service Provider. Off until an ASP is chosen.',
            'type' => 'bool',
            'default' => false,
        ],
        'einvoicing_format' => [
            'label' => 'E-invoicing export format',
            'help' => 'Structured format used for the e-invoicing export.',
            'type' => 'enum',
            'options' => ['pint_ae_json' => 'PINT-AE (JSON)', 'ubl_xml' => 'UBL 2.1 (XML)'],
            'default' => 'pint_ae_json',
        ],
    ],
];
