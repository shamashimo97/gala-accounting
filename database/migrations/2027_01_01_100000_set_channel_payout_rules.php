<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When each channel pays (Owner, 18 Dec 2026): Airbnb the day after check-in, in bulk payouts; Booking.com
 * once per reservation, on the Thursday after check-out; Expedia about 30 days after check-out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channels', fn (Blueprint $table) => $table->string('payout_basis', 20)->default('check_out')->change());

        DB::table('channels')->where('code', 'airbnb')->update(['payout_basis' => 'check_in', 'payout_days' => 1]);
        DB::table('channels')->whereIn('code', ['booking_com', 'booking'])->update(['payout_basis' => 'check_out_thursday', 'payout_days' => 0]);
        DB::table('channels')->where('code', 'expedia')->update(['payout_basis' => 'check_out', 'payout_days' => 30]);
    }

    public function down(): void
    {
        DB::table('channels')->where('code', 'airbnb')->update(['payout_basis' => 'check_in', 'payout_days' => 5]);
        DB::table('channels')->whereIn('code', ['booking_com', 'booking', 'expedia'])->update(['payout_basis' => 'check_out', 'payout_days' => 35]);
    }
};
