<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per series. The number is taken by incrementing this row inside the issuing transaction.
        Schema::create('serial_counters', function (Blueprint $table) {
            $table->id();
            $table->string('series', 40)->unique();
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30)->index();
            $table->string('series', 40);
            $table->unsignedBigInteger('number');
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('serial', 60)->index();
            $table->string('master_serial', 60)->nullable()->unique();
            $table->string('status', 20)->index();
            $table->foreignId('reservation_id')->constrained('reservations');
            $table->foreignId('landlord_id')->constrained('landlords');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('fee_agreement_id')->nullable()->constrained('fee_agreements');
            $table->foreignId('reservation_snapshot_id')->nullable()->constrained('reservation_snapshots');
            $table->foreignId('pro_forma_id')->nullable()->constrained('documents');
            $table->foreignId('credits_document_id')->nullable()->constrained('documents');
            $table->date('issue_date')->index();
            $table->date('date_of_supply');
            $table->date('conversion_due_date')->nullable()->index();
            $table->char('currency', 3)->default('AED');
            $table->decimal('net', 14, 2);
            $table->decimal('vat', 14, 2);
            $table->decimal('gross', 14, 2);
            $table->longText('payload');
            $table->char('basis_hash', 64)->nullable();
            $table->char('content_hash', 64);
            $table->char('prev_hash', 64)->nullable();
            $table->char('chain_hash', 64)->nullable();
            $table->unsignedBigInteger('chain_position')->nullable();
            $table->string('pdf_path')->nullable();
            $table->char('pdf_hash', 64)->nullable();
            $table->string('source', 20)->default('system');
            $table->string('reason')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users');
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();

            // No gaps, no reuse: a number exists once per series (pro formas: once per version).
            $table->unique(['series', 'number', 'version']);
            $table->index(['reservation_id', 'type', 'status']);
        });

        Schema::create('document_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('documents');
            $table->unsignedSmallInteger('sort');
            $table->string('code', 40);
            $table->string('description');
            $table->decimal('quantity', 10, 2)->default(1);
            $table->decimal('unit_price', 14, 2);
            $table->decimal('discount', 14, 2)->default(0);
            $table->decimal('net', 14, 2);
            $table->decimal('vat_rate', 5, 2)->nullable();
            $table->decimal('vat', 14, 2)->default(0);
            $table->decimal('gross', 14, 2);
            $table->string('tax_code', 20)->nullable()->index();
        });

        // Tax invoices and credit notes can never be edited or deleted; pro formas may only change status.
        // Lines are never edited or deleted for any document.
        $doc = 'Tax invoices and credit notes are immutable';
        $line = 'Document lines are immutable';

        match (DB::getDriverName()) {
            'sqlite' => $this->sqlite($doc, $line),
            'mysql', 'mariadb' => $this->mysql($doc, $line),
            'pgsql' => $this->pgsql($doc, $line),
            default => null,
        };
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS documents_immutable() CASCADE; DROP FUNCTION IF EXISTS document_lines_immutable() CASCADE;');
        }

        Schema::dropIfExists('document_lines');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('serial_counters');
    }

    private function sqlite(string $doc, string $line): void
    {
        foreach (['UPDATE', 'DELETE'] as $action) {
            $name = strtolower($action);
            DB::unprepared("CREATE TRIGGER documents_no_{$name} BEFORE {$action} ON documents WHEN OLD.type NOT LIKE 'proforma%' BEGIN SELECT RAISE(ABORT, '{$doc}'); END");
            DB::unprepared("CREATE TRIGGER document_lines_no_{$name} BEFORE {$action} ON document_lines BEGIN SELECT RAISE(ABORT, '{$line}'); END");
        }
        DB::unprepared("CREATE TRIGGER documents_no_proforma_delete BEFORE DELETE ON documents WHEN OLD.type LIKE 'proforma%' BEGIN SELECT RAISE(ABORT, 'Pro formas are voided, never deleted'); END");
    }

    private function mysql(string $doc, string $line): void
    {
        foreach (['UPDATE', 'DELETE'] as $action) {
            $name = strtolower($action);
            DB::unprepared("CREATE TRIGGER documents_no_{$name} BEFORE {$action} ON documents FOR EACH ROW BEGIN IF OLD.type NOT LIKE 'proforma%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$doc}'; END IF; END");
            DB::unprepared("CREATE TRIGGER document_lines_no_{$name} BEFORE {$action} ON document_lines FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$line}'");
        }
    }

    private function pgsql(string $doc, string $line): void
    {
        DB::unprepared("CREATE FUNCTION documents_immutable() RETURNS trigger AS $$ BEGIN IF OLD.type NOT LIKE 'proforma%' THEN RAISE EXCEPTION '{$doc}'; END IF; IF TG_OP = 'DELETE' THEN RETURN OLD; END IF; RETURN NEW; END; $$ LANGUAGE plpgsql;
            CREATE TRIGGER documents_no_change BEFORE UPDATE OR DELETE ON documents FOR EACH ROW EXECUTE FUNCTION documents_immutable();
            CREATE FUNCTION document_lines_immutable() RETURNS trigger AS $$ BEGIN RAISE EXCEPTION '{$line}'; END; $$ LANGUAGE plpgsql;
            CREATE TRIGGER document_lines_no_change BEFORE UPDATE OR DELETE ON document_lines FOR EACH ROW EXECUTE FUNCTION document_lines_immutable();");
    }
};
