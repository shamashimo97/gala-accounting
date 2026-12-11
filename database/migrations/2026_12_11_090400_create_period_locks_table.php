<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('period_locks', function (Blueprint $table) {
            $table->id();
            $table->char('period', 7); // YYYY-MM, Dubai calendar month
            $table->string('entity_type', 20); // gala | landlord
            $table->unsignedBigInteger('entity_id')->nullable(); // landlord id (landlords arrive in phase 2)
            $table->text('reason')->nullable();
            $table->foreignId('locked_by')->constrained('users');
            $table->timestamp('locked_at');
            $table->foreignId('unlocked_by')->nullable()->constrained('users');
            $table->timestamp('unlocked_at')->nullable();
            $table->text('unlock_reason')->nullable();
            $table->timestamps();

            $table->index(['period', 'entity_type', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('period_locks');
    }
};
