<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner decisions of 2026-12-16 (DECISIONS.md 13 and 14):
 *  - referral agents earn a share of Gala's fee on the properties they brought, paid monthly;
 *  - the cleaning company is paid monthly on a self-billed invoice that Gala issues on its behalf.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('accounts')->insert(['book' => 'gala', 'code' => '6100', 'name' => 'Referral Commissions', 'type' => 'expense', 'dimension' => null, 'system' => true, 'created_at' => $now, 'updated_at' => $now]);

        Schema::table('suppliers', function (Blueprint $table) {
            // Gala issues this supplier's monthly cleaning invoice on its behalf (self-billing).
            $table->boolean('self_billed_cleaning')->default(false);
        });

        Schema::create('referral_agents', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('supplier_id')->constrained('suppliers');
            $table->boolean('vat_registered')->default(false);
            $table->unsignedTinyInteger('pay_day')->default(15); // day of the following month
            $table->text('notes')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('referral_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referral_agent_id')->constrained('referral_agents');
            $table->foreignId('property_id')->constrained('properties');
            $table->decimal('percent', 5, 2); // of the management fee base, taken out of Gala's fee
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['property_id', 'valid_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_agreements');
        Schema::dropIfExists('referral_agents');
        Schema::table('suppliers', fn (Blueprint $table) => $table->dropColumn('self_billed_cleaning'));
        DB::table('accounts')->where('book', 'gala')->where('code', '6100')->delete();
    }
};
