<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner expenses and extras (Hostaway "Expenses & Extras", or entered here). They are allocated to the
 * monthly property statement only: no journal, no VAT, no invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_expenses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hostaway_expense_id')->nullable()->unique();
            $table->unsignedBigInteger('hostaway_listing_id')->nullable()->index();
            $table->foreignId('property_id')->nullable()->constrained('properties'); // set by hand; else from the listing
            $table->date('expense_date');
            $table->string('concept');
            $table->string('category')->nullable();
            $table->decimal('amount', 14, 2); // Hostaway's sign: negative = expense charged to the owner, positive = extra
            $table->unsignedBigInteger('hostaway_reservation_id')->nullable();
            $table->boolean('hidden_in_hostaway')->default(false); // Hostaway keeps it off owner statements
            $table->string('source', 10)->default('hostaway'); // hostaway | manual
            $table->boolean('excluded')->default(false);
            $table->string('excluded_reason')->nullable();
            $table->json('payload')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_expenses');
    }
};
