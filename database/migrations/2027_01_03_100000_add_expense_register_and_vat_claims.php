<?php

use App\Services\Vat\VatReturnBuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Company expense register (Owner, 2026-12-19):
 *  - register_no: permanent, gapless purchase register number (PUR-000001…) issued at posting, in posting order.
 *  - received_on: the day the tax invoice reached Gala; with the invoice date it opens the input VAT claim window.
 *  - vat_claim_period / vat_claim_basis: the VAT return the input VAT is claimed in, and why that one.
 *  - vat_claim_return_id: set when that return is filed, so the claim can never move or be claimed twice.
 *  - source_url: where the bill is kept (Google Drive link); ct_treatment: corporate tax deductibility.
 *  - Account 1305 "Input VAT – awaiting claim": recoverable VAT posted in one period and claimed in a later one.
 *  - DTCM: a month can be recorded as waived by DTCM, and a payment can be made by card (no bank line).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_expenses', function (Blueprint $table) {
            $table->string('register_no', 20)->nullable()->unique()->after('ref');
            $table->dateTime('registered_at')->nullable()->after('register_no');
            $table->date('received_on')->nullable()->after('invoice_date');
            $table->string('vat_claim_period', 10)->nullable()->index();
            $table->string('vat_claim_basis', 30)->nullable();
            $table->string('vat_claim_note')->nullable();
            $table->foreignId('vat_claim_return_id')->nullable()->constrained('vat_returns');
            $table->string('source_url', 500)->nullable();
            $table->string('ct_treatment', 20)->default('deductible');
        });

        Schema::table('dtcm_remittances', function (Blueprint $table) {
            $table->string('kind', 12)->default('payment')->after('period'); // payment | waiver
            $table->string('method', 12)->default('bank')->after('kind'); // bank | card | owner
            $table->foreignId('bank_account_id')->nullable()->after('method')->constrained('bank_accounts');
            $table->foreignId('posted_entry_id')->nullable()->constrained('journal_entries'); // card / owner payment posted here
        });

        $now = now();
        if (DB::table('accounts')->where('book', 'gala')->where('code', '1305')->doesntExist()) {
            DB::table('accounts')->insert(['book' => 'gala', 'code' => '1305', 'name' => 'Input VAT – Awaiting claim', 'type' => 'asset', 'dimension' => null, 'system' => true, 'created_at' => $now, 'updated_at' => $now]);
        }

        // Existing postings keep exactly what they had: claimed in the quarter they were posted in.
        $vat = app(VatReturnBuilder::class);
        $number = 0;
        $expenses = DB::table('company_expenses')->whereIn('status', ['posted', 'reversed'])->orderBy('journal_entry_id')->orderBy('id')->get();
        foreach ($expenses as $expense) {
            $recoverable = DB::table('company_expense_lines')->where('company_expense_id', $expense->id)->where('vat_treatment', 'standard_recoverable')->sum('vat');
            $registeredAt = DB::table('journal_entries')->where('id', $expense->journal_entry_id)->value('created_at') ?? $expense->updated_at;
            DB::table('company_expenses')->where('id', $expense->id)->update([
                'register_no' => sprintf('PUR-%06d', ++$number),
                'registered_at' => $registeredAt,
                'vat_claim_period' => (float) $recoverable > 0 && $expense->posted_on ? $vat->periodFor(substr($expense->posted_on, 0, 10)) : null,
                'vat_claim_basis' => (float) $recoverable > 0 ? 'in_period' : 'no_vat',
            ]);
        }
        if ($number > 0) {
            DB::table('journal_counters')->insertOrIgnore(['series' => 'PUR', 'last_number' => 0]);
            DB::table('journal_counters')->where('series', 'PUR')->update(['last_number' => $number]);
        }
    }

    public function down(): void
    {
        Schema::table('dtcm_remittances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('posted_entry_id');
            $table->dropConstrainedForeignId('bank_account_id');
            $table->dropColumn(['kind', 'method']);
        });
        Schema::table('company_expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vat_claim_return_id');
            $table->dropUnique(['register_no']);
            $table->dropIndex(['vat_claim_period']);
            $table->dropColumn(['register_no', 'registered_at', 'received_on', 'vat_claim_period', 'vat_claim_basis', 'vat_claim_note', 'source_url', 'ct_treatment']);
        });
        DB::table('journal_counters')->where('series', 'PUR')->delete();
    }
};
