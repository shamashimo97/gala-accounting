<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Gala Guests' own expense accounts, one per category (Follow-up 5 §8). */
    private const EXPENSE_ACCOUNTS = [
        '6000' => 'Operations', '6010' => 'Marketing', '6020' => 'Software and Subscriptions', '6030' => 'Office and Rent',
        '6040' => 'Staff Costs', '6050' => 'Cleaning', '6060' => 'Maintenance of Own Assets', '6070' => 'Professional Fees',
        '6080' => 'Bank Charges', '6090' => 'Other Expenses',
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::EXPENSE_ACCOUNTS as $code => $name) {
            DB::table('accounts')->insert(['book' => 'gala', 'code' => $code, 'name' => $name, 'type' => 'expense', 'dimension' => null, 'system' => true, 'created_at' => $now, 'updated_at' => $now]);
        }

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->char('country', 2)->default('AE');
            $table->string('emirate', 20)->nullable();
            $table->string('trn', 15)->nullable()->index();
            $table->string('address', 500)->nullable();
            $table->string('email')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('recurring_expense_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers');
            $table->string('description');
            $table->foreignId('account_id')->constrained('accounts');
            $table->string('cost_centre', 30)->nullable();
            $table->decimal('net', 14, 2);
            $table->string('vat_treatment', 40);
            $table->string('frequency', 12); // monthly | quarterly | yearly
            $table->date('next_due');
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('company_expenses', function (Blueprint $table) {
            $table->id();
            $table->string('ref', 20)->unique(); // EXP-000001, our internal id
            $table->foreignId('supplier_id')->constrained('suppliers');
            $table->string('supplier_invoice_no', 100)->nullable();
            $table->string('invoice_key', 120)->nullable()->index(); // normalised invoice no., for the duplicate guard
            $table->date('invoice_date')->nullable();
            $table->char('currency', 3)->default('AED');
            $table->decimal('fx_rate', 14, 6)->default(1);
            $table->string('cost_centre', 30)->nullable();
            $table->string('status', 12)->default('draft'); // draft | posted | reversed
            $table->decimal('net', 14, 2)->default(0);   // AED
            $table->decimal('vat', 14, 2)->default(0);   // AED, as charged by the supplier
            $table->decimal('gross', 14, 2)->default(0); // AED, payable to the supplier
            $table->date('posted_on')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries');
            $table->date('paid_on')->nullable();
            $table->string('payment_reference', 100)->nullable();
            $table->foreignId('payment_entry_id')->nullable()->constrained('journal_entries');
            $table->foreignId('recurring_expense_rule_id')->nullable()->constrained('recurring_expense_rules');
            $table->text('notes')->nullable();
            $table->string('reversal_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('posted_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('company_expense_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_expense_id')->constrained('company_expenses')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->string('description');
            $table->foreignId('account_id')->constrained('accounts');
            $table->string('vat_treatment', 40);
            $table->string('tax_code', 20);
            $table->decimal('net_fcy', 14, 2);  // in the invoice currency
            $table->decimal('vat_fcy', 14, 2)->default(0);
            $table->decimal('net', 14, 2);      // AED
            $table->decimal('vat', 14, 2)->default(0); // AED: supplier VAT, or the self-accounted VAT for reverse charge
            $table->decimal('vat_rate', 5, 2)->default(0);
        });

        Schema::create('statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained('landlords');
            $table->char('period', 7); // YYYY-MM
            $table->string('number', 40)->unique(); // ST-LL0001-2026-10
            $table->string('status', 10)->default('draft'); // draft | final | locked
            $table->decimal('opening', 14, 2)->default(0);
            $table->decimal('closing', 14, 2)->default(0);
            $table->decimal('paid_out', 14, 2)->default(0);
            $table->longText('payload')->nullable(); // the snapshot taken at finalisation
            $table->char('content_hash', 64)->nullable();
            $table->string('pdf_path')->nullable();
            $table->timestamp('finalised_at')->nullable();
            $table->foreignId('finalised_by')->nullable()->constrained('users');
            $table->timestamp('locked_at')->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['landlord_id', 'period']);
        });

        Schema::create('payouts', function (Blueprint $table) {
            $table->id();
            $table->string('ref', 20)->unique(); // PO-000001
            $table->foreignId('landlord_id')->constrained('landlords');
            $table->decimal('amount', 14, 2);
            $table->date('paid_on');
            $table->string('bank_reference', 100);
            $table->decimal('payable_before', 14, 2); // what could be paid at that moment
            $table->string('override_reason')->nullable();
            $table->char('pair_id', 36)->index();
            $table->string('status', 10)->default('recorded'); // recorded | reversed
            $table->string('reversal_reason')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        // A change to a landlord's payout bank details waits here until a second person approves it.
        Schema::create('landlord_bank_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained('landlords');
            $table->string('bank_name')->nullable();
            $table->string('bank_account_name')->nullable();
            $table->string('bank_iban', 34)->nullable();
            $table->string('bank_swift', 11)->nullable();
            $table->string('status', 10)->default('pending'); // pending | approved | rejected
            $table->foreignId('requested_by')->nullable()->constrained('users');
            $table->string('requested_source', 20)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note')->nullable();
            $table->timestamps();
            $table->index(['landlord_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['landlord_bank_changes', 'payouts', 'statements', 'company_expense_lines', 'company_expenses', 'recurring_expense_rules', 'suppliers'] as $table) {
            Schema::dropIfExists($table);
        }

        DB::table('accounts')->where('book', 'gala')->whereIn('code', array_keys(self::EXPENSE_ACCOUNTS))->delete();
    }
};
