<?php

namespace Tests\Feature\Bank;

use App\Enums\DiscrepancyStatus;
use App\Models\BankLineMatch;
use App\Models\Discrepancy;
use App\Models\ExpectedMovement;
use App\Services\Bank\BankAccounts;
use App\Services\Bank\ReservationAllocator;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ReservationAllocatorTest extends TestCase
{
    use BuildsBank, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBank();
    }

    private function allocator(): ReservationAllocator
    {
        return app(ReservationAllocator::class);
    }

    private function movementFor(int $hostawayId): ExpectedMovement
    {
        return ExpectedMovement::where('source', 'channel_payout')->whereHas('reservation', fn ($q) => $q->where('hostaway_reservation_id', $hostawayId))->firstOrFail();
    }

    public function test_a_guest_transfer_with_a_surcharge_is_ranked_by_name_and_allocated_with_the_surcharge_held_apart(): void
    {
        $this->stay(9101, overrides: ['guestName' => 'Matthew Joseph Harris']);
        $this->stay(9102, overrides: ['guestName' => 'Dana Lewis']);
        $this->at('2026-10-11 09:00');

        // Hostaway expects 2,006.00; the guest sent 5.26% more.
        $this->upload($this->client, '0.00', [['2026-10-07', 'IPP MATTHEW JOSEPH HARRIS MATTHEW HARRIS', 'FT001', '2111.58']]);
        $line = $this->line($this->client, '2111.58');

        $ranked = $this->allocator()->rank($line);
        $this->assertSame($this->movementFor(9101)->id, $ranked->first()['movement']->id);
        $this->assertTrue($ranked->first()['named']);
        $this->assertSame(10558, $ranked->first()['difference']);

        $this->actingAs($this->accountant)->post(route('bank.lines.allocate', $line), ['reservations' => [$ranked->first()['movement']->id]])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('matched', $line->fresh()->status);
        $this->assertSame(ExpectedMovement::MATCHED, $this->movementFor(9101)->fresh()->status);
        $this->assertTrue($this->movementFor(9102)->isOpen()); // Dana's stay is still waiting
        $variance = BankLineMatch::where('bank_line_id', $line->id)->where('kind', BankLineMatch::VARIANCE)->sole();
        $this->assertSame(['guest_surcharge', '105.58'], [$variance->category, $variance->amount]);
        $this->assertSame('-105.58', $this->gl('2470')); // held as a liability until its treatment is decided
        $this->assertSame(['2111.58', '2006.00'], [$this->gl('1000'), $this->gl('1100')]); // only Dana's receivable is left
    }

    public function test_a_named_guest_paying_the_exact_amount_is_suggested_for_bulk_confirmation(): void
    {
        $this->stay(9103, overrides: ['guestName' => 'Ionut Boacsa']);
        $this->at('2026-10-11 09:00');
        $this->upload($this->client, '0.00', [['2026-10-06', 'IR IONUT BOACSA RENT', 'FT002', '2006.00']]);

        $line = $this->line($this->client, '2006.00');
        $this->assertSame(['reservation', 'suggested'], [$line->match_method, $line->status]);
        $this->assertGreaterThanOrEqual(95, $line->confidence);

        $this->matching()->confirm($line, null, $this->accountant);
        $this->assertSame(ExpectedMovement::MATCHED, $this->movementFor(9103)->fresh()->status);
    }

    public function test_two_stays_of_the_same_guest_are_never_allocated_without_a_person(): void
    {
        $this->stay(9104, overrides: ['guestName' => 'Dana Lewis']);
        $this->stay(9105, overrides: ['guestName' => 'Dana Lewis']);
        $this->at('2026-10-11 09:00');
        $this->upload($this->client, '0.00', [['2026-10-07', 'A2A DANA LEWIS', 'FT003', '2006.00']]);
        $line = $this->line($this->client, '2006.00');

        $this->assertNull($this->allocator()->confident($line));
        $this->assertCount(2, $this->allocator()->rank($line));
        $this->assertSame([], $this->allocator()->allocateConfident([$line], $this->accountant)['allocated']);
    }

    public function test_a_payment_link_account_takes_guest_money_and_the_link_surcharge_is_held(): void
    {
        $link = app(BankAccounts::class)->create(['name' => 'Payment link', 'bank' => 'Nomod', 'currency' => 'AED', 'type' => 'card', 'opening_balance' => '0', 'opening_date' => '2026-10-01'], $this->accountant);
        $this->stay(9106, overrides: ['guestName' => 'Vitalii Antonenko']);
        $this->at('2026-10-11 09:00');
        $this->upload($link, '0.00', [['2026-10-06', 'Nomod #526 MC Vitalii Antonenko', 'N526', '2182.53']]);
        $line = $this->line($link, '2182.53');

        $this->allocator()->allocate($line, [$this->movementFor(9106)->id], $this->accountant);

        $this->assertSame('matched', $line->fresh()->status);
        $this->assertSame('-176.53', $this->gl('2470'));
        $this->assertSame('2182.53', $this->gl($link->glCode()));
    }

    public function test_discrepancies_show_the_road_to_zero_and_an_allocate_button_with_the_likely_guest(): void
    {
        $this->stay(9107, overrides: ['guestName' => 'Matthew Harris']);
        $this->at('2026-10-11 09:00');
        $this->upload($this->client, '0.00', [['2026-10-07', 'IPP MATTHEW HARRIS', 'FT004', '2111.58']]);
        $line = $this->line($this->client, '2111.58');
        Discrepancy::create(['type' => 'bank_unmatched', 'check_code' => 'bank', 'severity' => 'medium', 'subject' => "bank:{$line->id}", 'summary' => 'Bank movement not explained',
            'status' => DiscrepancyStatus::Open, 'detected_at' => now(), 'last_detected_at' => now(), 'link' => route('bank.review', ['line' => $line->id], false)]);

        $this->actingAs($this->owner)->get(route('discrepancies.index'))->assertOk()
            ->assertSee('Road to zero')->assertSee('Allocate to reservation')->assertSee('Likely Matthew Harris');

        $this->get(route('bank.review', ['queue' => 'all', 'line' => $line->id]))->assertOk()->assertSee('Allocate to reservation')->assertSee('Matthew Harris');
    }

    public function test_the_command_runs_a_plan_and_a_dry_run_posts_nothing(): void
    {
        $this->stay(9108, overrides: ['guestName' => 'Jack Watson']);
        $this->at('2026-10-11 09:00');
        $this->upload($this->client, '0.00', [['2026-10-07', 'IPP J WATSON', 'FT005', '2182.53']]);
        $line = $this->line($this->client, '2182.53');
        $path = storage_path('framework/testing-plan.json');
        File::put($path, json_encode([['line' => $line->id, 'reservations' => [$this->movementFor(9108)->id]]]));

        $this->artisan('bank:allocate', ['--plan' => $path, '--dry-run' => true])->assertSuccessful();
        $this->assertNotSame('matched', $line->fresh()->status);

        $this->artisan('bank:allocate', ['--plan' => $path])->assertSuccessful();
        $this->assertSame('matched', $line->fresh()->status);
        File::delete($path);
    }

    public function test_a_direct_guest_can_pay_in_instalments_and_the_last_one_carries_the_surcharge(): void
    {
        $link = app(BankAccounts::class)->create(['name' => 'Payment link', 'bank' => 'Nomod', 'currency' => 'AED', 'type' => 'card', 'opening_balance' => '0', 'opening_date' => '2026-10-01'], $this->accountant);
        $this->stay(9109, overrides: ['guestName' => 'Vitalii Antonenko', 'channelId' => 2000, 'channelName' => 'direct']);
        app(\App\Services\Bank\ExpectedMovements::class)->sync();
        $movement = $this->movementFor(9109);
        $expected = $movement->expected_net;
        $this->at('2026-10-11 09:00');
        $this->upload($link, '0.00', [['2026-10-06', 'Nomod #526 Vitalii Antonenko', 'N526', '700.00'], ['2026-10-07', 'Nomod #527 Vitalii Antonenko', 'N527', '700.00'],
            ['2026-10-08', 'Nomod #528 Vitalii Antonenko', 'N528', Money::decimal(Money::fils($expected) - 140000 + 24000)]]);

        $this->allocator()->allocate($this->line($link, '700.00', '2026-10-06'), [$movement->id], $this->accountant);
        $this->assertSame(ExpectedMovement::PARTIAL, $movement->fresh()->status);
        $this->allocator()->allocate($this->line($link, '700.00', '2026-10-07'), [$movement->id], $this->accountant);
        $this->assertSame([ExpectedMovement::PARTIAL, '1400.00'], [$movement->fresh()->status, $movement->fresh()->matched_amount]);

        $this->allocator()->allocate($this->line($link, Money::decimal(Money::fils($expected) - 140000 + 24000)), [$movement->id], $this->accountant);

        $this->assertSame(ExpectedMovement::MATCHED, $movement->fresh()->status);
        $this->assertSame(['0.00', '-240.00'], [$this->gl('1100'), $this->gl('2470')]);
    }
}
