<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A foreign-currency account keeps its balances in its own currency; the ledger stays in AED.
        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->decimal('opening_rate', 14, 6)->nullable()->after('opening_balance'); // AED per 1 unit, at the opening date
        });

        Schema::table('statement_imports', function (Blueprint $table) {
            $table->decimal('fx_rate', 14, 6)->nullable()->after('closing_balance'); // AED per 1 unit, at the bank date
        });
    }

    public function down(): void
    {
        Schema::table('statement_imports', fn (Blueprint $table) => $table->dropColumn('fx_rate'));
        Schema::table('bank_accounts', fn (Blueprint $table) => $table->dropColumn('opening_rate'));
    }
};
