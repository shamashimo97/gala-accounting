<?php

namespace Tests\Feature\Ledger;

use App\Enums\Role;
use App\Models\Account;
use App\Models\JournalEntry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Documents\BuildsInvoicing;
use Tests\TestCase;

class LedgerScreensTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        $this->setUpInvoicing();
    }

    public function test_the_ledger_screens_show_both_books_and_the_mirror_check(): void
    {
        $property = $this->unit();
        $landlord = $property->landlord;
        $reservation = $this->book($property, 5001);
        $this->convert();
        $this->actingAs($this->userWithRole(Role::ReadOnly));

        $this->get(route('ledger.index'))->assertOk()
            ->assertSee('every landlord\'s mirror check holds', false)->assertSee($landlord->code)->assertSee('1,300.34')->assertSee('Matches')
            ->assertDontSee('Manual journal');

        $this->get(route('ledger.landlord', $landlord))->assertOk()->assertSee('Due from Gala Guests')->assertSee('2,006.00')->assertSee('1,300.34');
        $this->get(route('ledger.landlord', [$landlord, 'view' => 'gala']))->assertOk()->assertSee('GG-JE-000001');

        $this->get(route('ledger.trial-balance'))->assertOk()->assertSee('Balanced')->assertSee('Management Fee Income')->assertSee('329.20');
        $this->get(route('ledger.trial-balance', ['landlord_id' => $landlord->id, 'as_of' => '2026-10-31']))->assertOk()->assertSee('Rental Revenue')->assertSee('2,000.00')->assertDontSee('329.20');
        $csv = $this->get(route('ledger.trial-balance', ['format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('4000,"Management Fee Income",income,0.00,329.20', $csv);

        $this->get(route('ledger.account', [Account::of('gala', '2200')]))->assertOk()->assertSee('16.46');
        $this->get(route('ledger.account', [Account::of('landlord', '4500'), 'landlord_id' => $landlord->id]))->assertOk()->assertSee('2,000.00');
        $this->get(route('ledger.account', [Account::of('landlord', '4500')]))->assertNotFound();

        // Journals: filters by stage, kind and pair.
        $this->get(route('ledger.journals'))->assertOk()->assertSee('GG-JE-000001')->assertSee('GG-MEMO-000001');
        $this->get(route('ledger.journals', ['stage' => 'S3b', 'kind' => 'posted']))->assertOk()->assertSee('Management fee')->assertDontSee('Cleaning recovery, reservation');
        $s2 = JournalEntry::where('stage', 'S2')->where('book', 'gala')->sole();
        $this->get(route('ledger.journals', ['pair_id' => $s2->pair_id]))->assertOk()->assertSee($s2->ref)->assertSee($landlord->code.'-JE-000001')->assertDontSee('GG-JE-000002');
        $this->get(route('ledger.journals', ['kind' => 'memo', 'reversals' => 'only']))->assertOk()->assertSee('Reversed');

        // An entry page shows both sides of the pair.
        $this->get(route('ledger.entry', $s2))->assertOk()->assertSee('OTA Receivable')->assertSee('Client Money')->assertSee('Due from Gala Guests')->assertSee('Rental Revenue');

        // The reservation page shows the lifecycle with both sides of each stage.
        $this->get(route('reservations.show', $reservation))->assertOk()->assertSee('Lifecycle and journals')
            ->assertSee('S3b')->assertSee('Dr Management Fee Expense 329.20')->assertSee('Cr Management Fee Income 329.20');
    }

    public function test_only_accountants_and_super_admins_can_post_a_manual_journal(): void
    {
        $landlord = $this->unit()->landlord;
        $input = [
            'scope' => 'pair', 'date' => '2026-12-11', 'memo' => 'Goodwill credit agreed with the owner', 'landlord_id' => $landlord->id,
            'lines' => [['account' => '4000', 'debit' => '25.00'], ['account' => '2000', 'credit' => '25.00'], ['account' => '', 'debit' => '', 'credit' => '']],
            'landlord_lines' => [['account' => '1500', 'debit' => '25.00'], ['account' => '5600', 'credit' => '25.00']],
        ];

        foreach ([Role::ReadOnly, Role::Operations] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->get(route('ledger.create'))->assertForbidden();
            $this->post(route('ledger.store'), $input)->assertForbidden();
        }
        $this->assertSame(0, JournalEntry::count());

        $accountant = $this->userWithRole(Role::Accountant);
        $this->actingAs($accountant);
        $this->get(route('ledger.create'))->assertOk()->assertSee('Post journal');

        // Missing reason and one-sided client money are sent back with a message.
        $this->post(route('ledger.store'), ['memo' => ''] + $input)->assertSessionHasErrors('memo');
        $this->post(route('ledger.store'), ['scope' => 'gala'] + $input)->assertSessionHasErrors('lines');
        $this->assertSame(0, JournalEntry::count());

        $this->post(route('ledger.store'), $input)->assertRedirect()->assertSessionHas('status');
        $entry = JournalEntry::where('book', 'gala')->sole();
        $this->assertSame('S13', $entry->stage);
        $this->assertSame($accountant->id, $entry->created_by);
        $this->assertSame('ui', $entry->source);
        $this->get(route('ledger.entry', $entry))->assertOk()->assertSee('Goodwill credit agreed with the owner');
        $this->get(route('ledger.index'))->assertOk()->assertSee('25.00')->assertSee('Matches');
    }

    public function test_the_ledger_needs_a_login(): void
    {
        $this->get(route('ledger.index'))->assertRedirect(route('login'));
        $this->get(route('ledger.journals'))->assertRedirect(route('login'));
    }
}
