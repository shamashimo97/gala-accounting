<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registers behind the reconciliation screens (Owner, 2026-12-16):
 *  - dtcm_remittances: Tourism Dirham / govt fee payments to DTCM, each with its payment proof.
 *  - cleaning_charges: what the cleaning company charged (or was paid) per reservation.
 *  - recurring_expense_rules: the day it is due and the words that identify it on the bank statement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dtcm_remittances', function (Blueprint $table) {
            $table->id();
            $table->string('ref', 20)->unique();
            $table->char('period', 7)->index(); // YYYY-MM: the month of stays the payment covers
            $table->foreignId('property_id')->nullable()->constrained('properties'); // null = all properties for the month
            $table->decimal('amount', 14, 2);
            $table->date('paid_on');
            $table->string('reference', 100); // DTCM payment / transaction number
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries'); // the bank payment in the ledger, when linked
            $table->string('notes')->nullable();
            $table->string('status', 12)->default('recorded'); // recorded | reversed
            $table->string('reversal_reason')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('cleaning_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations');
            $table->unsignedBigInteger('hostaway_reservation_id')->nullable()->index();
            $table->foreignId('property_id')->nullable()->constrained('properties');
            $table->date('service_date');
            $table->decimal('amount', 14, 2);
            $table->string('reference', 100)->nullable(); // job / invoice / payment reference from the cleaning company
            $table->string('source', 10)->default('manual'); // manual | upload
            $table->string('upload_name')->nullable();
            $table->string('notes')->nullable();
            $table->boolean('void')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::table('recurring_expense_rules', function (Blueprint $table) {
            $table->unsignedTinyInteger('due_day')->nullable()->after('frequency');
            $table->string('bank_pattern', 100)->nullable()->after('due_day');
        });
    }

    public function down(): void
    {
        Schema::table('recurring_expense_rules', fn (Blueprint $table) => $table->dropColumn(['due_day', 'bank_pattern']));
        Schema::dropIfExists('cleaning_charges');
        Schema::dropIfExists('dtcm_remittances');
    }
};
