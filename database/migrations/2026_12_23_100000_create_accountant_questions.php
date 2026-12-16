<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-12-16: open tax questions are listed for the accountant, who answers them in the app.
 * An answer sets the switch it belongs to, so bookings waiting on it move on by themselves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accountant_questions', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('answer')->nullable();
            $table->text('answer_note')->nullable();
            $table->foreignId('answered_by')->nullable()->constrained('users');
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accountant_questions');
    }
};
