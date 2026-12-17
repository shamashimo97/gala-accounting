<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The words that identify a supplier's payments on the bank statement. The cleaning company is paid to
 * Kalyani Karuppaih (Owner, 2026-12-17), so the self-billed cleaning supplier starts with KALYANI.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', fn (Blueprint $table) => $table->string('bank_pattern', 100)->nullable()->after('self_billed_cleaning'));
        DB::table('suppliers')->where('self_billed_cleaning', true)->whereNull('bank_pattern')->update(['bank_pattern' => 'KALYANI']);
    }

    public function down(): void
    {
        Schema::table('suppliers', fn (Blueprint $table) => $table->dropColumn('bank_pattern'));
    }
};
