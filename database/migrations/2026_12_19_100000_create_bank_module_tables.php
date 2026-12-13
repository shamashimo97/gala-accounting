<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Client money and Gala Guests' own money sit in separate bank accounts, so they get separate ledger
        // accounts. Everything posted to 1000 so far was client money (channel receipts, payouts) or was
        // posted before the split; 1000 becomes the client money bank and 1010 the operating bank.
        DB::table('accounts')->where('book', 'gala')->where('code', '1000')->update(['name' => 'Bank – Client Money']);
        foreach ([['1010', 'Bank – Operating', 'asset'], ['3900', 'Opening Balances', 'equity'], ['6810', 'Foreign Exchange Differences', 'expense']] as [$code, $name, $type]) {
            DB::table('accounts')->insertOrIgnore(['book' => 'gala', 'code' => $code, 'name' => $name, 'type' => $type, 'dimension' => null, 'system' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        Schema::create('bank_parser_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique(); // usually the bank's name
            $table->json('columns')->nullable();   // field => column heading in the bank's file
            $table->string('date_format', 20)->nullable();
            $table->boolean('invert_sign')->default(false); // the bank shows money out as positive
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('bank', 100);
            $table->string('iban', 40)->nullable();
            $table->char('currency', 3)->default('AED');
            $table->string('type', 20); // operating | client_money | card | other
            $table->decimal('opening_balance', 14, 2)->default(0); // in the account's currency
            $table->date('opening_date');
            $table->foreignId('account_id')->constrained('accounts'); // the ledger account this bank account is
            $table->foreignId('bank_parser_profile_id')->nullable()->constrained('bank_parser_profiles');
            $table->foreignId('opening_entry_id')->nullable()->constrained('journal_entries');
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('bank_cycles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_id')->constrained('bank_accounts');
            $table->char('period', 7);              // YYYY-MM
            $table->unsignedTinyInteger('number');  // 1, 2, 3
            $table->date('from_date');
            $table->date('to_date');
            $table->string('status', 20)->default('awaiting_upload');
            $table->decimal('statement_opening', 14, 2)->nullable(); // as printed on the statement
            $table->decimal('statement_closing', 14, 2)->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users');
            $table->timestamp('unlocked_at')->nullable();
            $table->foreignId('unlocked_by')->nullable()->constrained('users');
            $table->string('unlock_reason')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();
            $table->unique(['bank_account_id', 'period', 'number']);
        });

        Schema::table('statement_imports', function (Blueprint $table) {
            $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts');
            $table->string('status', 12)->default('committed'); // preview | committed | discarded
            $table->decimal('opening_balance', 14, 2)->nullable();
            $table->decimal('closing_balance', 14, 2)->nullable();
            $table->longText('preview')->nullable(); // the parsed lines and checks, until the upload is confirmed
            $table->string('parser', 20)->nullable(); // how the lines were read: csv, xlsx, mt940, camt053, pdf_text, pdf_ai
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
        });

        Schema::table('bank_lines', function (Blueprint $table) {
            $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts');
            $table->foreignId('bank_cycle_id')->nullable()->constrained('bank_cycles');
            $table->date('value_date')->nullable();
            $table->decimal('running_balance', 14, 2)->nullable();
            $table->char('currency', 3)->default('AED');
            $table->decimal('fx_rate', 14, 6)->default(1);     // to AED, at the bank date
            $table->decimal('amount_fcy', 14, 2)->nullable();  // the amount in the account's currency when it is not AED
            $table->string('status', 12)->default('unmatched'); // unmatched | suggested | matched
            $table->json('suggestion')->nullable();
            $table->unsignedTinyInteger('confidence')->nullable();
            $table->string('match_method', 30)->nullable();
            $table->timestamp('matched_at')->nullable();
            $table->foreignId('matched_by')->nullable()->constrained('users');
            $table->index(['bank_account_id', 'status']);
        });

        Schema::create('expected_movements', function (Blueprint $table) {
            $table->id();
            $table->string('key', 80)->unique(); // what it stands for, e.g. channel_payout:reservation:12
            $table->string('source', 30);        // channel_payout | owner_payout | fee_transfer | supplier_bill | govt_fees | vat_payment | manual
            $table->string('direction', 3);      // in | out
            $table->string('account_type', 20);  // which kind of bank account it should move through
            $table->foreignId('channel_id')->nullable()->constrained('channels');
            $table->foreignId('landlord_id')->nullable()->constrained('landlords');
            $table->foreignId('reservation_id')->nullable()->constrained('reservations');
            $table->nullableMorphs('subject');   // the payout, statement, expense or VAT return it comes from
            $table->string('reference', 140)->nullable();       // what we expect to read in the bank narrative
            $table->string('batch_reference', 100)->nullable(); // the channel's payout batch, from its payout report
            $table->string('description');
            $table->decimal('gross', 14, 2)->default(0);
            $table->decimal('deductions', 14, 2)->default(0);   // OTA commission, processor fees, withholding
            $table->decimal('expected_net', 14, 2);             // always positive; direction says which way
            $table->decimal('reported_net', 14, 2)->nullable(); // the exact figure from the channel's payout report
            $table->char('currency', 3)->default('AED');
            $table->date('expected_date');
            $table->unsignedSmallInteger('tolerance_days')->default(7);
            $table->string('status', 20)->default('expected'); // expected | due | overdue | matched | partially_matched | written_off
            $table->decimal('matched_amount', 14, 2)->default(0);
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries'); // already in the ledger: a bank match only links
            $table->timestamp('written_off_at')->nullable();
            $table->foreignId('written_off_by')->nullable()->constrained('users');
            $table->string('write_off_reason')->nullable();
            $table->timestamps();
            $table->index(['status', 'expected_date']);
            $table->index('batch_reference');
        });

        Schema::create('bank_line_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_line_id')->constrained('bank_lines');
            $table->foreignId('expected_movement_id')->nullable()->constrained('expected_movements');
            $table->string('kind', 12);               // expected | variance | explained
            $table->string('category', 30)->nullable(); // for a variance or an explained line
            $table->decimal('amount', 14, 2);         // signed like the bank line
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries');
            $table->boolean('posted')->default(false); // this match posted the journal (false: it linked to one already there)
            $table->string('note', 500)->nullable();
            $table->json('details')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users');
            $table->string('reverse_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('bank_match_rules', function (Blueprint $table) {
            $table->id();
            $table->string('pattern', 100);            // found in the bank narrative, ignoring case and punctuation
            $table->string('direction', 3)->nullable(); // in | out | either
            $table->string('category', 30);            // what such a line is
            $table->string('gl_account', 10)->nullable();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers');
            $table->string('note')->nullable();
            $table->unsignedInteger('hits')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_match_rules');
        Schema::dropIfExists('bank_line_matches');
        Schema::dropIfExists('expected_movements');
        Schema::table('bank_lines', function (Blueprint $table) {
            $table->dropIndex(['bank_account_id', 'status']);
            $table->dropConstrainedForeignId('bank_account_id');
            $table->dropConstrainedForeignId('bank_cycle_id');
            $table->dropConstrainedForeignId('matched_by');
            $table->dropColumn(['value_date', 'running_balance', 'currency', 'fx_rate', 'amount_fcy', 'status', 'suggestion', 'confidence', 'match_method', 'matched_at']);
        });
        Schema::table('statement_imports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_account_id');
            $table->dropConstrainedForeignId('confirmed_by');
            $table->dropColumn(['status', 'opening_balance', 'closing_balance', 'preview', 'parser', 'confirmed_at']);
        });
        Schema::dropIfExists('bank_cycles');
        Schema::dropIfExists('bank_accounts');
        Schema::dropIfExists('bank_parser_profiles');
        DB::table('accounts')->where('book', 'gala')->where('code', '1000')->update(['name' => 'Bank']);
    }
};
