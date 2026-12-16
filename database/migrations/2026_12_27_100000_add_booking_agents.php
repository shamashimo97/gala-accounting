<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Booking agents (Owner, 2026-12-16): an agent with a referral agreement sells a stay as a disclosed agent,
 * like an OTA. The guest pays Gala Guests the full amount; Gala then pays the agent their percentage out of
 * the landlord's money. The agent's cut is a channel charge, taken off before the management fee.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            $table->string('kind', 10)->default('ota');            // ota | direct | agent | other
            $table->decimal('agent_percent', 5, 2)->nullable();     // agents only: their cut of what the guest paid
            $table->string('agent_payee')->nullable();              // who is paid, as on the agreement
            $table->boolean('active')->default(true);
        });
        DB::table('channels')->where('code', 'direct')->update(['kind' => 'direct']);
        DB::table('channels')->where('code', 'other')->update(['kind' => 'other']);

        // A booking can be put under an agent by hand (Hostaway shows it as a direct booking); a sync keeps that.
        Schema::table('reservations', function (Blueprint $table) {
            $table->foreignId('channel_assigned_by')->nullable()->constrained('users');
            $table->timestamp('channel_assigned_at')->nullable();
        });

        $now = now();
        DB::table('accounts')->insertOrIgnore([
            ['book' => 'gala', 'code' => '2450', 'name' => 'Booking Agent Commission Payable', 'type' => 'liability', 'dimension' => 'channel', 'system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['book' => 'landlord', 'code' => '5530', 'name' => 'Booking Agent Commission', 'type' => 'expense', 'dimension' => 'channel', 'system' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('channel_assigned_by');
            $table->dropColumn('channel_assigned_at');
        });
        Schema::table('channels', fn (Blueprint $table) => $table->dropColumn(['kind', 'agent_percent', 'agent_payee', 'active']));
        DB::table('accounts')->where(fn ($q) => $q->where('book', 'gala')->where('code', '2450'))
            ->orWhere(fn ($q) => $q->where('book', 'landlord')->where('code', '5530'))->delete();
    }
};
