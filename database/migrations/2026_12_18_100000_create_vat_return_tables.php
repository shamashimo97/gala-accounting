<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per VAT return that someone has started to work on: Gala Guests' own, or a landlord's
        // when Gala files for that landlord. Figures are always rebuilt from source; what was filed is frozen here.
        Schema::create('vat_returns', function (Blueprint $table) {
            $table->id();
            $table->string('entity_type', 10); // gala | landlord
            $table->foreignId('landlord_id')->nullable()->constrained('landlords');
            $table->string('period', 7); // 2026-Q4, or 2026-11 for a landlord on monthly returns
            $table->date('from_date');
            $table->date('to_date');
            $table->date('due_date');
            $table->string('status', 15)->default('draft'); // draft | reviewed | ready_to_file | filed | paid
            $table->boolean('refund_requested')->default(false);

            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('ready_by')->nullable()->constrained('users');
            $table->timestamp('ready_at')->nullable();
            $table->char('figures_hash', 64)->nullable(); // of the boxes when marked ready; filing checks nothing moved

            $table->foreignId('filed_by')->nullable()->constrained('users');
            $table->timestamp('filed_at')->nullable();
            $table->date('filed_on')->nullable();
            $table->string('fta_reference', 100)->nullable();
            $table->longText('payload')->nullable(); // vat201.json exactly as filed
            $table->string('payload_path')->nullable();
            $table->char('payload_sha256', 64)->nullable();
            $table->string('pdf_path')->nullable();
            $table->char('pdf_sha256', 64)->nullable();
            $table->decimal('payable', 14, 2)->nullable(); // Box 14 as filed; negative = excess recoverable
            $table->foreignId('closing_journal_entry_id')->nullable()->constrained('journal_entries');

            $table->foreignId('paid_by')->nullable()->constrained('users');
            $table->timestamp('paid_at')->nullable();
            $table->date('paid_on')->nullable();
            $table->decimal('paid_amount', 14, 2)->nullable();
            $table->string('payment_reference', 100)->nullable();
            $table->foreignId('payment_journal_entry_id')->nullable()->constrained('journal_entries');

            $table->timestamps();
            $table->unique(['entity_type', 'landlord_id', 'period']);
        });

        // The adjustment column of the return: bad-debt relief, apportionment wash-ups, corrections of earlier periods.
        Schema::create('vat_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vat_return_id')->constrained('vat_returns');
            $table->string('box', 3);
            $table->decimal('amount', 14, 2)->default(0); // signed
            $table->decimal('vat', 14, 2)->default(0); // signed
            $table->string('reason_type', 30); // bad_debt_relief | input_apportionment | prior_period_error | other
            $table->string('correction_route', 30); // not_a_correction | next_return_adjustment | voluntary_disclosure
            $table->string('relates_to_period', 7)->nullable();
            $table->text('note');
            $table->string('contra_account', 10)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('removed_by')->nullable()->constrained('users');
            $table->timestamp('removed_at')->nullable();
            $table->string('removal_reason')->nullable();
            $table->timestamps();
        });

        // What the FTA Audit File's company table asks for.
        Schema::table('companies', function (Blueprint $table) {
            $table->string('legal_name_ar')->nullable();
            $table->string('tax_agency_name')->nullable();
            $table->string('tan', 30)->nullable();
            $table->string('tax_agent_name')->nullable();
            $table->string('taan', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['legal_name_ar', 'tax_agency_name', 'tan', 'tax_agent_name', 'taan']));
        Schema::dropIfExists('vat_adjustments');
        Schema::dropIfExists('vat_returns');
    }
};
