<?php

namespace Tests\Feature\Bank;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankCycle;
use App\Models\BankLine;
use App\Models\JournalEntry;
use App\Models\StatementImport;
use App\Services\Bank\BankAccounts;
use App\Services\Bank\BankStatementParser;
use App\Services\Bank\BankStatements;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class BankStatementTest extends TestCase
{
    use BuildsBank, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBank();
    }

    public function test_a_bank_account_gets_its_own_ledger_account_an_opening_entry_and_three_cycles_a_month(): void
    {
        $this->assertSame(['1000', '1010'], [$this->client->glCode(), $this->operating->glCode()]);
        $this->assertSame(['0.00', '10000.00', '-10000.00'], [$this->gl('1000'), $this->gl('1010'), $this->gl('3900')]);
        $this->assertSame('OPEN', JournalEntry::findOrFail($this->operating->opening_entry_id)->stage);

        // The IBAN is shown masked and never reaches the audit log.
        $this->assertSame('•••• 3456', $this->client->maskedIban());
        $this->assertStringNotContainsString('AE0703312345678901234', json_encode(AuditLog::all()->toArray()));

        $this->assertSame(
            ['2026-10 C1 2026-10-01..2026-10-10 awaiting_upload', '2026-10 C2 2026-10-11..2026-10-20 awaiting_upload', '2026-10 C3 2026-10-21..2026-10-31 awaiting_upload'],
            $this->client->cycles->map(fn (BankCycle $c) => "{$c->label()} {$c->from_date->format('Y-m-d')}..{$c->to_date->format('Y-m-d')} {$c->status}")->all(),
        );

        // A third account gets the next free ledger code; the cycle boundaries are a setting.
        app(Settings::class)->set('bank_cycle_1_end', 8);
        $card = app(BankAccounts::class)->create(['name' => 'Company Card', 'currency' => 'AED', 'type' => 'card', 'opening_balance' => '0', 'opening_date' => '2026-10-01'], $this->accountant);
        $this->assertSame('1020', $card->glCode());
        $this->assertSame(['2026-10-08', '2026-10-09'], [$card->cycles[0]->to_date->format('Y-m-d'), $card->cycles[1]->from_date->format('Y-m-d')]);

        // Cycles that have ended with no statement are due; overdue after the grace days.
        $this->at('2026-10-12 08:00');
        $due = $this->cycles()->due();
        $this->assertSame([3, false], [$due->count(), $due->firstWhere('bank_account_id', $this->client->id)->overdue]);
        $this->at('2026-10-14 08:00');
        $this->assertTrue($this->cycles()->due()->firstWhere('bank_account_id', $this->client->id)->overdue);
    }

    public function test_a_statement_is_previewed_first_and_committed_only_on_confirmation_with_the_file_kept(): void
    {
        $this->at('2026-10-11 09:00');
        $file = $this->csv('10000.00', [
            ['2026-10-02', 'DEWA BILL PAYMENT', 'DEWA-1', '-450.00'],
            ['2026-10-03', 'MONTHLY ACCOUNT FEE', '', '-25.00'],
        ]);

        $import = $this->preview($this->operating, $file);

        $this->assertSame(['preview', 0, true], [$import->status, BankLine::count(), $import->preview['can_commit']]);
        $this->assertSame([1000000, 952500, 2, 0], [$import->preview['opening'], $import->preview['closing'], $import->preview['new'], $import->preview['duplicates']]);
        $this->assertSame(BankCycle::UPLOADED, $this->cycle($this->operating, '2026-10', 1)->status);

        $import = app(BankStatements::class)->confirm($import, $this->accountant);

        $this->assertSame(['committed', 2, 'csv'], [$import->status, $import->rows, $import->parser]);
        Storage::disk('local')->assertExists($import->path);
        $this->assertSame(hash('sha256', Storage::disk('local')->get($import->path)), $import->sha256);
        $this->assertSame([$import->id, $import->id], BankLine::pluck('statement_import_id')->all());
        $this->assertSame($this->accountant->id, $import->confirmed_by);

        $cycle = $this->cycle($this->operating, '2026-10', 1);
        $this->assertSame(['10000.00', '9525.00', BankCycle::MATCHING], [$cycle->statement_opening, $cycle->statement_closing, $cycle->status]);
        $this->assertSame([1000000, 952500], [$this->cycles()->openingBalance($cycle), $this->cycles()->closingBalance($cycle)]);
        $this->assertSame(0, JournalEntry::where('stage', 'BNK')->count()); // nothing is posted by an upload
    }

    public function test_the_same_file_is_refused_and_an_overlapping_statement_only_adds_what_is_new(): void
    {
        $this->at('2026-10-21 09:00');
        $first = [
            ['2026-10-02', 'DEWA BILL PAYMENT', 'DEWA-1', '-450.00'],
            ['2026-10-03', 'MONTHLY ACCOUNT FEE', '', '-25.00'],
        ];
        $this->upload($this->operating, '10000.00', $first);

        // [RULE] The exact same file is never imported twice.
        try {
            $this->preview($this->operating, $this->csv('10000.00', $first));
            $this->fail('The duplicate upload was accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('already uploaded', $e->errors()['file'][0]);
        }

        // [RULE] An overlapping statement: the lines already held are recognised and skipped.
        $import = $this->preview($this->operating, $this->csv('10000.00', [...$first, ['2026-10-12', 'ETISALAT', 'ETI-9', '-300.00']], 'october-to-12.csv'));
        $this->assertSame([1, 2, true], [$import->preview['new'], $import->preview['duplicates'], $import->preview['can_commit']]);
        app(BankStatements::class)->confirm($import, $this->accountant);

        $this->assertSame(3, BankLine::count());
        $this->assertSame(['9525.00', '9225.00'], [$this->cycle($this->operating, '2026-10', 1)->statement_closing, $this->cycle($this->operating, '2026-10', 2)->statement_closing]);

        // A statement made only of lines already held has nothing to commit.
        $again = $this->preview($this->operating, $this->csv('9975.00', [['2026-10-03', 'MONTHLY ACCOUNT FEE', '', '-25.00']], 'one-line.csv'));
        $this->assertFalse($again->preview['can_commit']);
    }

    public function test_a_statement_that_does_not_add_up_or_does_not_carry_on_cannot_be_committed(): void
    {
        $this->at('2026-10-11 09:00');

        // The closing balance is not opening + lines: a line is missing.
        $broken = UploadedFile::fake()->createWithContent('broken.csv', implode("\r\n", [
            'Statement of account', 'Date,Description,Reference,Amount,Balance',
            '2026-10-02,DEWA,DEWA-1,-450.00,9550.00', '2026-10-05,RENT,R-1,-1000.00,8000.00',
        ]));
        $import = $this->preview($this->operating, $broken, ['opening_balance' => '10000.00', 'closing_balance' => '8000.00']);
        $this->assertFalse(collect($import->preview['checks'])->firstWhere('key', 'adds_up')['ok']);
        $this->assertFalse($import->preview['can_commit']);

        try {
            app(BankStatements::class)->confirm($import, $this->accountant);
            $this->fail('A statement that does not add up was committed.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('cannot be committed', $e->errors()['file'][0]);
        }

        // The opening balance is not the balance already held for the account.
        $gap = $this->preview($this->operating, $this->csv('9000.00', [['2026-10-06', 'DU', 'DU-1', '-100.00']], 'gap.csv'));
        $this->assertFalse(collect($gap->preview['checks'])->firstWhere('key', 'opening')['ok']);
        $this->assertStringContainsString('earlier statement is missing', collect($gap->preview['checks'])->firstWhere('key', 'opening')['detail']);

        // Lines in the future do not fit a cycle.
        $future = $this->preview($this->operating, $this->csv('10000.00', [['2026-10-30', 'LATER', 'X', '-1.00']], 'future.csv'));
        $this->assertFalse(collect($future->preview['checks'])->firstWhere('key', 'range')['ok']);

        // A discarded preview leaves nothing behind and the file can be uploaded again later.
        app(BankStatements::class)->discard($gap);
        $this->assertSame(['discarded', 0], [$gap->fresh()->status, BankLine::count()]);
        $this->assertSame('preview', $this->preview($this->operating, $this->csv('9000.00', [['2026-10-06', 'DU', 'DU-1', '-100.00']], 'gap.csv'))->status);
    }

    public function test_a_statement_that_starts_before_the_opening_date_keeps_only_the_lines_from_that_date(): void
    {
        $this->at('2026-10-11 09:00');

        // [RULE] The bank exported from September: those lines are inside the opening balance, so they are left out.
        $import = $this->preview($this->operating, $this->csv('10301.00', [
            ['2026-09-15', 'OLD RENT', 'R-0', '-300.00'],
            ['2026-09-28', 'OLD FEE', 'F-0', '-1.00'],
            ['2026-10-02', 'DEWA BILL PAYMENT', 'DEWA-1', '-450.00'],
        ], 'from-september.csv'));

        $this->assertTrue($import->preview['can_commit'], json_encode($import->preview['checks']));
        $this->assertSame([1, 0], [$import->preview['new'], $import->preview['duplicates']]);
        $this->assertStringContainsString('2 dated before', collect($import->preview['checks'])->firstWhere('key', 'lines')['detail']);

        app(BankStatements::class)->confirm($import, $this->accountant);
        $this->assertSame(['2026-10-02'], BankLine::pluck('booked_on')->map(fn ($d) => $d->format('Y-m-d'))->all());
        $cycle = $this->cycle($this->operating, '2026-10', 1);
        $this->assertSame(['10000.00', '9550.00'], [$cycle->statement_opening, $cycle->statement_closing]);

        // A September statement that does not end at the opening balance is still refused.
        $wrong = $this->preview($this->operating, $this->csv('10500.00', [
            ['2026-09-20', 'OLD', 'O-1', '-100.00'],
            ['2026-10-05', 'DU', 'DU-1', '-100.00'],
        ], 'wrong-september.csv'));
        $this->assertFalse(collect($wrong->preview['checks'])->firstWhere('key', 'opening')['ok']);
    }

    public function test_a_bank_layout_is_mapped_once_and_remembered_as_a_parser_profile(): void
    {
        $this->at('2026-10-11 09:00');
        $file = UploadedFile::fake()->createWithContent('adcb.csv', implode("\r\n", [
            'Txn Dt;Narr;Chq No;Withdrawn;Deposited;Bal',
            '02/10/2026;DEWA BILL;DEWA-1;450.00;;9550.00',
            '03/10/2026;INTEREST;;;5.00;9555.00',
        ]));

        // The headings are not recognised: the preview asks for a mapping and shows what the file has.
        $import = $this->preview($this->operating, $file);
        $this->assertTrue($import->preview['needs_mapping']);
        $this->assertSame(['Txn Dt', 'Narr', 'Chq No', 'Withdrawn', 'Deposited', 'Bal'], $import->preview['headers']);

        $import = app(BankStatements::class)->remap($import, [
            'columns' => ['date' => 'Txn Dt', 'description' => 'Narr', 'reference' => 'Chq No', 'debit' => 'Withdrawn', 'credit' => 'Deposited', 'balance' => 'Bal'],
            'date_format' => 'd/m/Y', 'save_profile' => 'ADCB',
        ]);
        $this->assertTrue($import->preview['can_commit'], json_encode($import->preview['checks']));
        $this->assertSame([-45000, 500], array_column($import->preview['rows'], 'amount'));

        app(BankStatements::class)->confirm($import, $this->accountant);
        $this->assertSame('ADCB', $this->operating->fresh()->profile->name);

        // The next file in the same layout needs no mapping.
        $next = $this->preview($this->operating, UploadedFile::fake()->createWithContent('adcb-2.csv', implode("\r\n", [
            'Txn Dt;Narr;Chq No;Withdrawn;Deposited;Bal', '06/10/2026;DU;DU-1;100.00;;9455.00',
        ])));
        $this->assertSame([false, true], [$next->preview['needs_mapping'], $next->preview['can_commit']]);
    }

    public function test_mt940_camt053_xlsx_and_pdf_text_statements_are_read(): void
    {
        $parser = app(BankStatementParser::class);

        $mt940 = $parser->parse(UploadedFile::fake()->createWithContent('s.sta', implode("\r\n", [
            ':20:STMT', ':25:AE070331234567890123456', ':60F:C261001AED10000,00',
            ':61:2610021002D450,00NTRFDEWA-1//B1', ':86:DEWA BILL PAYMENT',
            ':61:2610031003C2006,00NTRFHM9001//B2', ':86:AIRBNB PAYMENTS', ':62F:C261003AED11556,00',
        ])));
        $this->assertSame(['mt940', 1000000, 1155600, [-45000, 200600]], [$mt940['parser'], $mt940['opening'], $mt940['closing'], array_column($mt940['rows'], 'amount')]);

        $camt = $parser->parse(UploadedFile::fake()->createWithContent('s.xml', '<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><Stmt>'
            .'<Bal><Tp><CdOrPrtry><Cd>OPBD</Cd></CdOrPrtry></Tp><Amt Ccy="AED">10000.00</Amt><CdtDbtInd>CRDT</CdtDbtInd></Bal>'
            .'<Bal><Tp><CdOrPrtry><Cd>CLBD</Cd></CdOrPrtry></Tp><Amt Ccy="AED">9550.00</Amt><CdtDbtInd>CRDT</CdtDbtInd></Bal>'
            .'<Ntry><Amt Ccy="AED">450.00</Amt><CdtDbtInd>DBIT</CdtDbtInd><BookgDt><Dt>2026-10-02</Dt></BookgDt><ValDt><Dt>2026-10-02</Dt></ValDt><AcctSvcrRef>DEWA-1</AcctSvcrRef><AddtlNtryInf>DEWA BILL PAYMENT</AddtlNtryInf></Ntry>'
            .'</Stmt></BkToCstmrStmt></Document>'));
        $this->assertSame(['camt053', 1000000, 955000, -45000, '2026-10-02'], [$camt['parser'], $camt['opening'], $camt['closing'], $camt['rows'][0]['amount'], $camt['rows'][0]['booked_on']]);

        $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        foreach ([['Emirates NBD statement'], ['Date', 'Description', 'Reference', 'Debit', 'Credit', 'Balance'], ['2026-10-02', 'DEWA', 'DEWA-1', 450, null, 9550], ['2026-10-03', 'AIRBNB', 'HM9001', null, 2006, 11556]] as $cells) {
            $writer->addRow(Row::fromValues($cells));
        }
        $writer->close();
        $xlsx = $parser->parse(new UploadedFile($path, 'statement.xlsx', null, null, true));
        $this->assertSame(['xlsx', 1000000, 1155600, [-45000, 200600]], [$xlsx['parser'], $xlsx['opening'], $xlsx['closing'], array_column($xlsx['rows'], 'amount')]);

        $pdf = $parser->pdfText(implode("\n", [
            'Emirates NBD   Statement of Account', 'Opening Balance 10,000.00',
            '02/10/2026 DEWA BILL PAYMENT DEWA-1 450.00 9,550.00',
            '03/10/2026 AIRBNB PAYMENTS HM9001 2,006.00 11,556.00', 'Closing Balance 11,556.00',
        ]));
        $this->assertSame([[-45000, 200600], 1000000, 1155600], [array_column($pdf['rows'], 'amount'), $pdf['opening'], $pdf['closing']]);
    }

    public function test_a_foreign_currency_account_keeps_its_own_balances_and_posts_in_aed_at_the_rate_of_the_bank_date(): void
    {
        $this->at('2026-10-11 09:00');
        $usd = app(BankAccounts::class)->create(['name' => 'USD Operating', 'currency' => 'USD', 'type' => 'other', 'opening_balance' => '1000.00', 'opening_rate' => '3.6725', 'opening_date' => '2026-10-01'], $this->accountant);
        $this->assertSame('3672.50', $this->gl($usd->glCode()));

        $file = $this->csv('1000.00', [['2026-10-04', 'STRIPE FEE', 'STR-1', '-10.00']], 'usd.csv');
        $this->assertFalse($this->preview($usd, $file)->preview['can_commit']); // no rate yet

        $import = app(BankStatements::class)->confirm(app(BankStatements::class)->remap(StatementImport::latest('id')->first(), ['fx_rate' => '3.6800']), $this->accountant);
        $line = $import->bankLines->first();
        $this->assertSame(['-36.80', '-10.00', 'USD', '3.680000'], [$line->amount, $line->amount_fcy, $line->currency, $line->fx_rate]);
        $this->assertSame(99000, $this->cycles()->closingBalance($this->cycle($usd, '2026-10', 1))); // USD 990.00
    }

    public function test_only_accountants_and_owners_manage_the_bank_and_the_account_list_never_shows_a_full_iban(): void
    {
        $this->assertTrue($this->accountant->can('manage-bank'));
        $this->assertTrue($this->owner->can('unlock-bank-cycles'));
        $this->assertFalse($this->accountant->can('unlock-bank-cycles'));
        $this->assertFalse($this->userWithRole(Role::ReadOnly)->can('manage-bank'));
        $this->assertArrayNotHasKey('iban', BankAccount::first()->toArray());
    }
}
