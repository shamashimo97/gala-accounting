<?php

return [

    /*
    | Timestamps are stored in UTC. Dates of supply, invoice dates, period
    | boundaries and everything shown to users are Dubai calendar dates.
    */
    'timezone' => 'Asia/Dubai',

    'invitation_expiry_days' => 7,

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
