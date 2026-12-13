<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expected_movements', function (Blueprint $table) {
            $table->date('overdue_on')->nullable()->after('expected_date'); // after this day the money is "missing"
            $table->boolean('estimate')->default(false)->after('overdue_on'); // not yet backed by a ledger entry or a payout report
            $table->json('details')->nullable()->after('estimate');
        });
    }

    public function down(): void
    {
        Schema::table('expected_movements', fn (Blueprint $table) => $table->dropColumn(['overdue_on', 'estimate', 'details']));
    }
};
