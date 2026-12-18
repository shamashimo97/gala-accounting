<?php

namespace Tests\Feature\Documents;

use App\Enums\Role;
use App\Models\AccountantQuestion;
use App\Models\Channel;
use App\Models\Reservation;
use App\Services\Documents\ProFormaService;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountantQuestionsTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        $this->setUpInvoicing();
        // The live default is now "VAT plus municipality" (accountant payout master, 18 Dec 2026); these tests cover the question flow from "hold".
        app(Settings::class)->set('expedia_uplift_treatment', 'hold');
    }

    private function expedia(bool $registered, int $id): Reservation
    {
        // 2,000 + 300 cleaning + 60 Tourism Dirham = 2,360; Expedia charges 12% on top: 2,643.20.
        return $this->book($this->unit($registered), $id, ['channelId' => 2005, 'channelName' => 'expedia', 'totalPrice' => 2643.20]);
    }

    private function answer(string $key, string $answer, ?string $note = null)
    {
        return $this->actingAs($this->userWithRole(Role::Accountant))
            ->post(route('accountant-questions.answer', $key), ['answer' => $answer, 'note' => $note]);
    }

    public function test_the_page_lists_the_open_questions_and_the_dashboard_links_to_it(): void
    {
        $this->actingAs($this->userWithRole(Role::Accountant));

        $this->get(route('accountant-questions.index'))->assertOk()
            ->assertSee('What is that 12%?')
            ->assertSee('Who does that VAT belong to?');

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('Questions for the accountant')
            ->assertSee('10 open tax question(s)');
    }

    public function test_only_the_accountant_or_an_admin_can_answer(): void
    {
        $this->actingAs($this->userWithRole(Role::Operations))
            ->post(route('accountant-questions.answer', 'expedia_uplift'), ['answer' => 'vat_and_municipality'])
            ->assertForbidden();

        $this->assertSame('hold', app(Settings::class)->get('expedia_uplift_treatment'));
    }

    public function test_expedia_bookings_wait_for_the_answer_then_split_the_12_percent_and_invoice(): void
    {
        $reservation = $this->expedia(true, 7001);
        $this->assertSame(Reservation::BREAKDOWN_FLAGGED, $reservation->breakdown_status);
        $this->assertSame([7001], array_column($this->convert()['blocked'], 'hostaway_reservation_id'));

        $this->answer('expedia_uplift', 'vat_and_municipality', 'Per the FTA guidance')->assertRedirect(route('accountant-questions.index'));

        $reservation->refresh();
        $this->assertSame(Reservation::BREAKDOWN_TIES, $reservation->breakdown_status);
        $lines = $reservation->lines()->pluck('amount', 'code');
        $this->assertSame('115.00', $lines['vat_collected']);       // 5% of rent + cleaning
        $this->assertSame('168.20', $lines['municipality_fee']);    // the rest of the 12%

        $row = AccountantQuestion::where('key', 'expedia_uplift')->first();
        $this->assertSame('vat_and_municipality', $row->answer);
        $this->assertSame('Per the FTA guidance', $row->answer_note);

        // A registered owner's invoice carries Expedia's VAT.
        app(ProFormaService::class)->sync($reservation->fresh());
        $this->assertSame([7001], array_column($this->convert()['converted'], 'hostaway_reservation_id'));
        $this->assertSame('115.00', $this->invoice($reservation)->data()['totals']['vat'] ?? $this->invoice($reservation)->vat_total);
    }

    public function test_vat_collected_for_an_unregistered_owner_waits_then_goes_to_the_owner_as_rent(): void
    {
        $unit = $this->unit();
        $reservation = $this->book($unit, 7101, ['channelId' => 2002, 'channelName' => 'bookingcom', 'totalPrice' => 2460], [
            ['name' => 'baseRate', 'type' => 'price', 'title' => 'Base rate', 'total' => 2000],
            ['name' => 'cleaningFee', 'type' => 'fee', 'title' => 'Cleaning fee', 'total' => 300],
            ['name' => 'tourismFee', 'type' => 'tax', 'title' => 'Tourism Dirham', 'total' => 60],
            ['name' => 'vat', 'type' => 'tax', 'title' => 'VAT', 'total' => 100],
        ]);

        $blocked = collect($this->convert()['blocked'])->firstWhere('hostaway_reservation_id', 7101);
        $this->assertStringContainsString('not VAT-registered', implode(' ', $blocked['reasons']));

        $this->answer('unregistered_vat', 'owner_rent');
        app(ProFormaService::class)->sync($reservation->fresh()); // the 02:30 job

        $this->assertSame([7101], array_column($this->convert()['converted'], 'hostaway_reservation_id'));
        $data = $this->invoice($reservation)->data();
        $accommodation = collect($data['lines'])->firstWhere('code', 'accommodation');
        $this->assertSame('2100.00', $accommodation['gross']);
        $this->assertSame('0.00', $data['totals']['vat']);
        $this->assertSame('2460.00', $data['totals']['gross']);
    }

    public function test_the_ota_commission_answer_applies_to_every_channel(): void
    {
        $this->answer('ota_commission_vat', 'gala_reverse_charge');

        $this->assertSame(['gala_reverse_charge'], Channel::pluck('commission_vat_treatment')->unique()->values()->all());
    }

    public function test_an_unknown_answer_is_refused(): void
    {
        $this->answer('expedia_uplift', 'something_else')->assertSessionHasErrors('answer');
        $this->assertSame(0, AccountantQuestion::count());
    }
}
