<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UAE e-invoicing readiness (PINT AE over Peppol). Issued documents stay immutable: everything about their
 * electronic exchange lives in einvoice_submissions. The company gets the structured address PINT AE needs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('trade_licence_authority')->nullable();
            $table->string('address_street')->nullable();
            $table->string('address_city', 100)->nullable();
            $table->char('emirate', 3)->nullable();
        });

        Schema::create('einvoice_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('documents');
            $table->char('uuid', 36)->index();
            $table->string('connector', 30); // outbox | none | the ASP's name once one is appointed
            $table->string('status', 20)->index(); // queued | sent | accepted | rejected | failed
            $table->char('xml_hash', 64);
            $table->string('xml_path')->nullable();
            $table->string('asp_reference')->nullable();
            $table->text('message')->nullable();
            $table->json('response')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('einvoice_submissions');
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['trade_licence_authority', 'address_street', 'address_city', 'emirate']));
    }
};
