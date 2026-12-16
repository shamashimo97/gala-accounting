<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The accountant's tick against each VAT201 box, with the figures as they stood when ticked.
        Schema::create('vat_box_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vat_return_id')->constrained('vat_returns');
            $table->string('box', 3);
            $table->decimal('amount', 14, 2)->default(0);
            $table->decimal('vat', 14, 2)->default(0);
            $table->decimal('adjustment', 14, 2)->default(0);
            $table->text('note')->nullable();
            $table->foreignId('confirmed_by')->constrained('users');
            $table->timestamp('confirmed_at');
            $table->timestamps();
            $table->unique(['vat_return_id', 'box']);
        });

        // Free notes on a return, by the accountant or the owner; optionally about one box.
        Schema::create('vat_return_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vat_return_id')->constrained('vat_returns');
            $table->string('box', 3)->nullable();
            $table->text('body');
            $table->foreignId('user_id')->constrained('users');
            $table->timestamps();
        });

        Schema::table('vat_returns', function (Blueprint $table) {
            $table->text('review_note')->nullable()->after('reviewed_at');
        });
    }

    public function down(): void
    {
        Schema::table('vat_returns', fn (Blueprint $table) => $table->dropColumn('review_note'));
        Schema::dropIfExists('vat_return_notes');
        Schema::dropIfExists('vat_box_confirmations');
    }
};
