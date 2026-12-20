<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each owner's payout rule (Owner, 20 Dec 2026): the owner balance on the statements is carried from month to
 * month; "monthly" owners are paid it on the 15th, "hold" owners have it kept by Gala at their instruction.
 * Haya PMG asked Gala to hold their funds for later investment (Owner, 18 Dec 2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('landlords', function (Blueprint $table) {
            $table->string('payout_rule', 10)->default('monthly'); // monthly | hold
            $table->string('payout_note', 255)->nullable();
        });

        DB::table('landlords')->where('legal_name', 'like', '%Haya%')->update([
            'payout_rule' => 'hold', 'payout_note' => 'Funds held by Gala at the owner\'s instruction, for later investment.',
        ]);
    }

    public function down(): void
    {
        Schema::table('landlords', function (Blueprint $table) {
            $table->dropColumn(['payout_rule', 'payout_note']);
        });
    }
};
