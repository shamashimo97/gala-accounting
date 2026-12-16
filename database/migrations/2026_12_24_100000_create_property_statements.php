<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Monthly owner statements per property: calendar month, pro rata by night, reconciled against Hostaway. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('landlord_id')->constrained('landlords');
            $table->char('period', 7); // YYYY-MM
            $table->string('number', 40)->unique(); // PS-P0001-2026-10
            $table->string('status', 10)->default('draft'); // draft | final
            $table->decimal('owner_share', 14, 2)->default(0); // pro rata, this month
            $table->decimal('future_owner_share', 14, 2)->default(0); // nights after the month, still to come
            $table->unsignedInteger('differences')->default(0);
            $table->json('reconciliation')->nullable(); // last Hostaway re-pull and what differed
            $table->timestamp('reconciled_at')->nullable();
            $table->longText('payload')->nullable(); // the snapshot taken at finalisation
            $table->char('content_hash', 64)->nullable();
            $table->string('pdf_path')->nullable();
            $table->timestamp('finalised_at')->nullable();
            $table->foreignId('finalised_by')->nullable()->constrained('users');
            $table->string('finalised_source', 20)->nullable(); // user | scheduler | backfill
            $table->timestamps();
            $table->unique(['property_id', 'period']);
            $table->index(['landlord_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_statements');
    }
};
