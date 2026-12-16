<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A fuller expense chart for Gala Guests' own costs, so every company expense lands on its own P&L line
 * (Decision: "Company expense chart of accounts"). Existing codes are untouched; insertOrIgnore keeps it re-runnable.
 */
return new class extends Migration
{
    private const ACCOUNTS = [
        ['4200', 'Other Income', 'income'],
        ['6005', 'Guest Supplies and Amenities', 'expense'],
        ['6015', 'Laundry and Linen', 'expense'],
        ['6025', 'Telephone and Internet', 'expense'],
        ['6035', 'Utilities', 'expense'],
        ['6045', 'Visas and Staff Government Fees', 'expense'],
        ['6055', 'Licences, Permits and DTCM Fees', 'expense'],
        ['6065', 'Travel and Transport', 'expense'],
        ['6075', 'Insurance', 'expense'],
        ['6085', 'Training and Recruitment', 'expense'],
        ['6095', 'Meals and Entertainment', 'expense'],
        ['6200', 'Depreciation', 'expense'],
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::ACCOUNTS as [$code, $name, $type]) {
            DB::table('accounts')->insertOrIgnore(['book' => 'gala', 'code' => $code, 'name' => $name, 'type' => $type, 'dimension' => null, 'system' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        // Accounts are never deleted (they may carry postings).
    }
};
