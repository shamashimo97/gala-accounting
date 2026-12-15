<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 9: the backfill from 2026-10-01. Each dry run and commit is kept with its report. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backfill_runs', function (Blueprint $table) {
            $table->id();
            $table->string('mode', 10); // dry_run, commit
            $table->date('from');
            $table->date('to');
            $table->string('status', 20); // running, completed, failed, refused
            $table->date('last_day')->nullable(); // last day fully committed (commit runs)
            $table->json('report')->nullable();
            $table->string('error', 2000)->nullable();
            $table->string('source', 20);
            $table->foreignId('started_by')->nullable()->constrained('users');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backfill_runs');
    }
};
