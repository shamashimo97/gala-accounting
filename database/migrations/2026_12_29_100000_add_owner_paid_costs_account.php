<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Costs Gala pays out of client money on an owner's behalf (building service charges, general fund, DEWA, repairs):
 * a landlord-book expense, so the owner's balance drops by what was paid for the unit.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('accounts')->where('book', 'landlord')->where('code', '5800')->doesntExist()) {
            $now = now();
            DB::table('accounts')->insert(['book' => 'landlord', 'code' => '5800', 'name' => 'Property Costs Paid for the Owner', 'type' => 'expense', 'dimension' => null, 'system' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('accounts')->where('book', 'landlord')->where('code', '5800')->delete();
    }
};
