<?php

namespace Tests\Feature\Bank;

use App\Enums\Role;
use App\Models\BankLine;
use App\Models\BankMatchRule;
use App\Models\ExpectedMovement;
use App\Models\StatementImport;
use App\Services\Bank\BankReports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BankScreensTest extends TestCase
{
    use BuildsBank, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBank();
    }

    public function test_a_statement_goes_from_upload_to_preview_to_match_review_to_a_locked_cycle_on_screen(): void
    {
        $stay = $this->stay(9001, overrides: ['channelId' => 2007, 'channelName' => 'expedia', 'channelReservationId' => 'EXP9001']);
        $this->at('2026-10-11 09:00');

        $this->get(route('bank.index'))->assertOk()->assertSee('ENBD Client Money')->assertSee('Bank cycles due')->assertSee('2026-10 C1');
        $this->get(route('bank.upload'))->assertOk()->assertSee('Drop the statement here');

        // Upload: nothing is imported, the preview shows the file next to what was read.
        $file = $this->csv('0.00', [['2026-10-07', 'EXPEDIA INC EXP9001', 'EX-1', '1950.00'], ['2026-10-09', 'ACCOUNT FEE', '', '-10.00']]);
        $this->post(route('bank.upload.preview'), ['bank_account_id' => $this->client->id, 'file' => $file])->assertRedirect();
        $import = StatementImport::latest('id')->first();
        $this->get(route('bank.imports.show', $import))->assertOk()->assertSee('Checks before commit')->assertSee('The file')->assertSee('What was read')->assertSee('EXPEDIA INC EXP9001')->assertSee('Commit 2 lines');
        $this->assertSame(0, BankLine::count());
        $this->get(route('bank.imports.file', $import))->assertOk()->assertDownload('statement.csv');

        $this->post(route('bank.imports.confirm', $import))->assertRedirect(route('bank.review', ['account' => $this->client->id]));
        $line = $this->line($this->client, '1950.00');
        $fee = $this->line($this->client, '-10.00');

        // Match review: the suggestion is laid out, with the shortfall waiting for a category and a note.
        $this->get(route('bank.review', ['line' => $line->id]))->assertOk()->assertSee('Suggested (70%)')->assertSee('Short payment')->assertSee('Left to explain')->assertSee('Confirm and post');
        $movement = ExpectedMovement::where('reservation_id', $stay->id)->sole();

        $this->post(route('bank.lines.confirm', $line), ['pick' => [$movement->id], 'amount' => [$movement->id => '2,006.00'],
            'variances' => [['category' => 'short_payment', 'amount' => '-56.00', 'expected_id' => $movement->id, 'note' => '']]])->assertSessionHasErrors('line');
        $this->post(route('bank.lines.confirm', $line), ['pick' => [$movement->id], 'amount' => [$movement->id => '2,006.00'],
            'variances' => [['category' => 'short_payment', 'amount' => '-56.00', 'expected_id' => $movement->id, 'note' => 'Relocation fee withheld']]])
            ->assertRedirect(route('bank.review', ['line' => $fee->id]))->assertSessionHas('status');

        // The unexpected line is explained and remembered as a rule.
        $this->get(route('bank.review', ['queue' => 'unexpected']))->assertOk()->assertSee('ACCOUNT FEE')->assertSee('Unexpected');
        $this->post(route('bank.lines.confirm', $fee), ['explain' => ['category' => 'bank_charges', 'note' => 'Monthly fee', 'save_rule' => 'ACCOUNT FEE']])->assertSessionHasNoErrors();
        $this->assertSame(['1940.00', '56.00', '10.00', 1], [$this->gl('1000'), $this->gl('6900', ['channel_id' => $stay->channel_id]), $this->gl('6080'), BankMatchRule::count()]);

        $this->get(route('bank.review', ['queue' => 'matched', 'line' => $line->id]))->assertOk()->assertSee('Relocation fee withheld')->assertSee('Unmatch');
        $this->get(route('bank.variances'))->assertOk()->assertSee('Relocation fee withheld');
        $this->get(route('bank.rules'))->assertOk()->assertSee('ACCOUNT FEE');
        $this->get(route('bank.expected'))->assertOk()->assertSee('Cash forecast')->assertSee('How long channels take to pay');
        $this->get(route('bank.missing'))->assertOk()->assertSee('Nothing is missing');

        // The cycle page shows the checks and locks; only the Owner sees and uses unlock.
        $cycle = $this->cycle($this->client, '2026-10', 1);
        $this->get(route('bank.cycles.show', $cycle))->assertOk()->assertSee('Everything ties')->assertSee('Lock cycle');
        $this->post(route('bank.cycles.lock', $cycle))->assertSessionHas('status');
        $this->get(route('bank.cycles.show', $cycle))->assertOk()->assertSee('Only the Owner can unlock');
        $this->post(route('bank.cycles.unlock', $cycle), ['unlock_reason' => 'Try'])->assertForbidden();
        $this->post(route('bank.lines.unmatch', $line), ['reason' => 'Locked'])->assertSessionHasErrors('cycle');

        $this->actingAs($this->owner)->post(route('bank.cycles.unlock', $cycle), ['unlock_reason' => 'Statement reissued'])->assertSessionHas('status');
        $this->assertNotSame('locked', $cycle->fresh()->status);
    }

    public function test_reports_and_the_reconciliation_statement_export(): void
    {
        $this->stay(9001);
        $this->at('2026-10-11 09:00');
        $this->upload($this->client, '0.00', [['2026-10-07', 'AIRBNB HM9001', 'TT1', '2006.00'], ['2026-10-08', '=HYPERLINK("http://x")', 'X-1', '5.00']]);
        $this->matching()->confirm($this->line($this->client, '2006.00'), null, $this->accountant);

        foreach (array_keys(BankReports::REPORTS) as $report) {
            $this->get(route('bank.reports', ['report' => $report, 'from' => '2026-10-01', 'to' => '2026-10-31']))->assertOk()->assertSee(BankReports::REPORTS[$report]);
            $xlsx = $this->get(route('bank.reports.export', ['report' => $report, 'from' => '2026-10-01', 'to' => '2026-10-31']))->assertOk();
            $this->assertStringStartsWith('PK', $xlsx->getContent());
        }

        $audit = app(BankReports::class)->incomeAudit('2026-10-01', '2026-10-31')->sole();
        $this->assertSame(['HM9001', '2006.00', '2006.00', '0.00', '2026-10-07', 'TT1', '2026-10 C1', 'statement.csv'],
            [$audit['confirmation'], $audit['expected'], $audit['received'], $audit['outstanding'], $audit['bank_date'], $audit['bank_reference'], $audit['cycle'], $audit['file']]);

        // The reconciliation statement: bank 2,011.00, less the unmatched 5.00, equals the ledger 2,006.00.
        $r = app(BankReports::class)->reconciliation($this->client, '2026-10-01', '2026-10-10');
        $this->assertSame([201100, 500, 0, 200600, 0, true, false], [$r['bank_aed_fils'], $r['unposted_fils'], $r['outstanding_fils'], $r['ledger_fils'], $r['difference_fils'], $r['ties'], $r['reconciled']]);

        $pdf = $this->get(route('bank.statement', [$this->client, 'pdf', 'from' => '2026-10-01', 'to' => '2026-10-10']))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringStartsWith('PK', $this->get(route('bank.statement', [$this->client, 'xlsx', 'from' => '2026-10-01', 'to' => '2026-10-10']))->assertOk()->getContent());

        // A narrative that looks like a formula is exported as text.
        $csv = $this->get(route('bank.reports.export', ['report' => 'expected-vs-received', 'from' => '2026-10-01', 'to' => '2026-10-31', 'format' => 'csv']))->assertOk()->getContent();
        $this->assertStringContainsString('HM9001', $csv);
    }

    public function test_people_who_cannot_manage_the_bank_can_look_but_not_touch(): void
    {
        $this->at('2026-10-11 09:00');
        $this->upload($this->operating, '10000.00', [['2026-10-03', 'ACCOUNT FEE', '', '-25.00']]);
        $line = $this->line($this->operating, '-25.00');
        $this->actingAs($this->userWithRole(Role::ReadOnly));

        $this->get(route('bank.index'))->assertOk();
        $this->get(route('bank.review', ['line' => $line->id]))->assertOk()->assertDontSee('>Confirm and post</button>', false);
        $this->get(route('bank.accounts'))->assertOk()->assertDontSee('AE07 0331')->assertDontSee('Add a bank account');
        $this->get(route('bank.upload'))->assertOk();

        $this->post(route('bank.lines.confirm', $line), ['explain' => ['category' => 'bank_charges']])->assertForbidden();
        $this->post(route('bank.upload.preview'), [])->assertForbidden();
        $this->post(route('bank.accounts.store'), [])->assertForbidden();
        $this->post(route('bank.rules.store'), [])->assertForbidden();
    }
}
