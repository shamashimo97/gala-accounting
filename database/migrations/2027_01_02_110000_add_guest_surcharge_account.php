<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What a guest pays above the Hostaway total (the Nomod / Tabby / card surcharge, the ~5% on some transfers) is held
 * here until its treatment is decided (Gala income with output VAT, or passed to the owner). It never sits in OTA
 * variance or the owner's revenue in the meantime.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('accounts')->where('book', 'gala')->where('code', '2470')->doesntExist()) {
            $now = now();
            DB::table('accounts')->insert(['book' => 'gala', 'code' => '2470', 'name' => 'Guest Surcharges Held (treatment pending)', 'type' => 'liability', 'dimension' => null, 'system' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('accounts')->where('book', 'gala')->where('code', '2470')->delete();
    }
};
