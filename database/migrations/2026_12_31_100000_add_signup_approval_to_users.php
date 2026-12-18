<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Self sign-up: a new account waits (signup_status = pending) until the owner approves it and picks its role. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('signup_status', 16)->nullable()->after('is_active');
            $table->string('requested_role', 32)->nullable()->after('signup_status');
            $table->string('signup_note', 500)->nullable()->after('requested_role');
            $table->foreignId('approved_by')->nullable()->after('signup_note')->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->index('signup_status');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['signup_status']);
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['signup_status', 'requested_role', 'signup_note', 'approved_at']);
        });
    }
};
