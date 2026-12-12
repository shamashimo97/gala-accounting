<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two books share one chart table. "Client Money – Landlord X" and "OTA Receivable – Airbnb" are one
     * account each plus a landlord or channel on the journal line, so a new landlord needs no new accounts.
     */
    private const ACCOUNTS = [
        // book, code, name, type, dimension
        ['gala', '1000', 'Bank', 'asset', null],
        ['gala', '1100', 'OTA Receivable', 'asset', 'channel'],
        ['gala', '1300', 'Input VAT – Recoverable', 'asset', null],
        ['gala', '1310', 'Input VAT – Reverse charge', 'asset', null],
        ['gala', '1320', 'VAT Refundable', 'asset', null],
        ['gala', '1900', 'Suspense / Discrepancies', 'asset', null],
        ['gala', '2000', 'Client Money', 'liability', 'landlord'],
        ['gala', '2100', 'DTCM / Govt Fees Payable', 'liability', null],
        ['gala', '2200', 'Output VAT – Standard rated', 'liability', null],
        ['gala', '2210', 'Output VAT – Reverse charge', 'liability', null],
        ['gala', '2300', 'VAT Control / Payable to FTA', 'liability', null],
        ['gala', '2400', 'Suppliers Payable', 'liability', null],
        ['gala', '3000', 'Owner Equity', 'equity', null],
        ['gala', '4000', 'Management Fee Income', 'income', null],
        ['gala', '4100', 'Cleaning Recovery', 'income', null],
        ['gala', '6900', 'OTA Variance', 'expense', 'channel'],

        ['landlord', '1500', 'Due from Gala Guests', 'asset', null],
        ['landlord', '1510', 'Bank / Cash Received', 'asset', null],
        ['landlord', '1600', 'Input VAT on Management Fee', 'asset', null],
        ['landlord', '2500', 'Tourism Dirham / Govt Fees Payable', 'liability', null],
        ['landlord', '2600', 'Output VAT', 'liability', null],
        ['landlord', '2610', 'VAT Accrued, Not Yet Invoiced', 'liability', null],
        ['landlord', '3500', 'Owner Equity', 'equity', null],
        ['landlord', '4500', 'Rental Revenue', 'income', 'channel'],
        ['landlord', '4510', 'Cleaning Fee Revenue', 'income', null],
        ['landlord', '4520', 'Other Guest Fee Revenue', 'income', null],
        ['landlord', '5500', 'OTA Commission Expense', 'expense', 'channel'],
        ['landlord', '5510', 'OTA Payment Processing', 'expense', 'channel'],
        ['landlord', '5520', 'OTA Resolutions and Adjustments', 'expense', 'channel'],
        ['landlord', '5600', 'Management Fee Expense', 'expense', null],
        ['landlord', '5610', 'VAT on Management Fee', 'expense', null],
        ['landlord', '5700', 'Cleaning Expense', 'expense', null],
    ];

    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('book', 10); // gala | landlord
            $table->string('code', 10);
            $table->string('name');
            $table->string('type', 12); // asset | liability | equity | income | expense
            $table->string('dimension', 10)->nullable(); // landlord | channel: required on every line of this account
            $table->boolean('system')->default(true);
            $table->timestamps();
            $table->unique(['book', 'code']);
        });

        // Journal numbers have their own counters: document serial counters are audited against documents.
        Schema::create('journal_counters', function (Blueprint $table) {
            $table->id();
            $table->string('series', 40)->unique();
            $table->unsignedBigInteger('last_number')->default(0);
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->string('book', 10);
            $table->foreignId('landlord_id')->nullable()->constrained('landlords'); // whose book, for landlord books
            $table->string('kind', 10); // posted | memo
            $table->unsignedBigInteger('number');
            $table->string('ref', 40)->unique(); // GG-JE-000001, LL0001-JE-000001, GG-MEMO-000001
            $table->date('entry_date')->index();
            $table->string('stage', 6)->nullable()->index();
            $table->char('pair_id', 36)->nullable()->index();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations');
            $table->foreignId('document_id')->nullable()->constrained('documents');
            $table->string('source_type', 40)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('description');
            $table->decimal('amount', 14, 2)->nullable(); // memo entries: the figure the memo records
            $table->json('details')->nullable();
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('journal_entries');
            $table->string('source', 20)->default('system');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamp('created_at');
            $table->index(['book', 'landlord_id', 'kind', 'entry_date']);
            $table->index(['reservation_id', 'stage']);
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained('journal_entries');
            $table->foreignId('account_id')->constrained('accounts');
            $table->foreignId('landlord_id')->nullable()->constrained('landlords');
            $table->foreignId('channel_id')->nullable()->constrained('channels');
            $table->decimal('debit', 14, 2)->default(0);
            $table->decimal('credit', 14, 2)->default(0);
            $table->string('tax_code', 20)->nullable();
            $table->string('description')->nullable();
            $table->index(['account_id', 'landlord_id']);
        });

        $now = now();
        DB::table('accounts')->insert(array_map(fn (array $a) => [
            'book' => $a[0], 'code' => $a[1], 'name' => $a[2], 'type' => $a[3], 'dimension' => $a[4], 'system' => true, 'created_at' => $now, 'updated_at' => $now,
        ], self::ACCOUNTS));

        // [RULE] Posted entries are immutable: no update, no delete, for entries and lines alike.
        foreach (['journal_entries' => 'Journal entries are immutable; post a reversal', 'journal_lines' => 'Journal lines are immutable; post a reversal'] as $table => $message) {
            match (DB::getDriverName()) {
                'sqlite' => collect(['UPDATE', 'DELETE'])->each(fn ($action) => DB::unprepared(
                    'CREATE TRIGGER '.$table.'_no_'.strtolower($action)." BEFORE {$action} ON {$table} BEGIN SELECT RAISE(ABORT, '{$message}'); END")),
                'mysql', 'mariadb' => collect(['UPDATE', 'DELETE'])->each(fn ($action) => DB::unprepared(
                    'CREATE TRIGGER '.$table.'_no_'.strtolower($action)." BEFORE {$action} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'")),
                'pgsql' => DB::unprepared("CREATE FUNCTION {$table}_immutable() RETURNS trigger AS \$\$ BEGIN RAISE EXCEPTION '{$message}'; END; \$\$ LANGUAGE plpgsql;
                    CREATE TRIGGER {$table}_no_change BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION {$table}_immutable();"),
                default => null,
            };
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS journal_entries_immutable() CASCADE; DROP FUNCTION IF EXISTS journal_lines_immutable() CASCADE;');
        }

        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('journal_counters');
        Schema::dropIfExists('accounts');
    }
};
