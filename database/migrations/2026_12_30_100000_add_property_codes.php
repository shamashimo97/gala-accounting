<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every property gets a permanent short ID (PR0001, PR0002, ...), used to tag its expenses
 * (sheets, bank lines, owner costs). Existing properties are numbered in creation order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->string('code', 10)->nullable()->unique()->after('id');
        });

        $n = 0;
        foreach (DB::table('properties')->orderBy('id')->pluck('id') as $id) {
            DB::table('properties')->where('id', $id)->update(['code' => sprintf('PR%04d', ++$n)]);
        }
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->dropColumn('code');
        });
    }
};
