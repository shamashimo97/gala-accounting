<?php

use App\Models\Discrepancy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Discrepancies now also cover things that are not a reservation: a serial series, a landlord's
        // ledger, a bank line, a VAT quarter. `subject` identifies the thing; `period` is the month it blocks.
        Schema::table('discrepancies', function (Blueprint $table) {
            $table->string('check_code', 30)->nullable()->index();
            $table->string('subject', 160)->nullable();
            $table->foreignId('landlord_id')->nullable()->constrained('landlords');
            $table->string('period', 7)->nullable()->index();
            $table->string('link')->nullable();
        });

        DB::table('discrepancies')->whereIn('type', ['breakdown_sum_mismatch', 'payout_mismatch', 'unclassified_finance_field', 'no_finance_breakdown', 'guest_vat_mismatch'])
            ->update(['check_code' => 'breakdown']);
        DB::table('discrepancies')->where('type', 'changed_after_conversion')->update(['check_code' => 'hostaway']);

        Discrepancy::with('reservation.listing.property')->whereNotNull('reservation_id')->each(function (Discrepancy $d) {
            DB::table('discrepancies')->where('id', $d->id)->update([
                'period' => $d->reservation?->check_in?->format('Y-m'),
                'landlord_id' => $d->reservation?->property()?->landlord_id,
            ]);
        });

        // When each channel is expected to pay, and who the OTA's commission is a service to (for VAT).
        Schema::table('channels', function (Blueprint $table) {
            $table->string('payout_basis', 10)->default('check_out');
            $table->unsignedSmallInteger('payout_days')->default(35);
            $table->string('commission_vat_treatment', 30)->default('undecided');
        });
        DB::table('channels')->where('code', 'airbnb')->update(['payout_basis' => 'check_in', 'payout_days' => 5]);
        DB::table('channels')->where('code', 'direct')->update(['payout_basis' => 'check_in', 'payout_days' => 0]);

        Schema::create('statement_imports', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20); // channel_payout | bank
            $table->foreignId('channel_id')->nullable()->constrained('channels');
            $table->string('original_name');
            $table->string('path');
            $table->string('sha256', 64)->unique();
            $table->string('format', 10); // csv | mt940
            $table->unsignedInteger('rows')->default(0);
            $table->date('from_date')->nullable();
            $table->date('to_date')->nullable();
            $table->foreignId('imported_by')->nullable()->constrained('users');
            $table->string('source', 20)->default('ui');
            $table->timestamps();
        });

        Schema::create('channel_payout_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('statement_import_id')->constrained('statement_imports');
            $table->foreignId('channel_id')->constrained('channels');
            $table->unsignedInteger('line_no');
            $table->date('payout_date');
            $table->string('reference', 100)->nullable();        // what the channel calls the booking
            $table->string('payout_reference', 100)->nullable(); // the channel's payout batch, as it appears in the bank
            $table->decimal('amount', 14, 2);
            $table->string('currency', 3)->default('AED');
            $table->string('description')->nullable();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries'); // the S4 entry it was recorded as
            $table->json('raw')->nullable();
            $table->timestamps();
            $table->index(['channel_id', 'reference']);
            $table->index('payout_reference');
        });

        Schema::create('bank_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('statement_import_id')->constrained('statement_imports');
            $table->unsignedInteger('line_no');
            $table->date('booked_on');
            $table->decimal('amount', 14, 2); // money in is positive, money out is negative
            $table->string('reference', 140)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('match_type', 30)->nullable(); // channel_payout | channel_batch | landlord_payout | govt_fees | supplier_payment
            $table->string('match_ref', 100)->nullable();
            $table->unsignedBigInteger('match_id')->nullable();
            $table->string('fingerprint', 64)->unique(); // the same bank movement is never imported twice
            $table->json('raw')->nullable();
            $table->timestamps();
            $table->index(['booked_on', 'amount']);
        });

        Schema::create('reconciliation_runs', function (Blueprint $table) {
            $table->id();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->string('source', 20);
            $table->foreignId('triggered_by')->nullable()->constrained('users');
            $table->json('results')->nullable();
            $table->unsignedInteger('raised')->default(0);
            $table->unsignedInteger('cleared')->default(0);
            $table->unsignedInteger('active_after')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_runs');
        Schema::dropIfExists('bank_lines');
        Schema::dropIfExists('channel_payout_lines');
        Schema::dropIfExists('statement_imports');
        Schema::table('channels', fn (Blueprint $table) => $table->dropColumn(['payout_basis', 'payout_days', 'commission_vat_treatment']));
        Schema::table('discrepancies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('landlord_id');
            $table->dropColumn(['check_code', 'subject', 'period', 'link']);
        });
    }
};
