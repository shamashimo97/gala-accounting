<?php

namespace Tests\Feature\Bank;

use App\Models\AccountantQuestion;
use App\Models\BankAccount;
use App\Models\Channel;
use App\Models\ExpectedMovement;
use App\Models\Reservation;
use App\Services\AccountantQuestions;
use App\Services\Bank\BankAccounts;
use App\Services\Bank\ExpectedMovements;
use App\Services\Documents\ProFormaService;
use App\Services\MasterData\ChannelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * A booking agent with a referral agreement sells a stay as a disclosed agent. The guest pays Gala Guests in
 * full (here by bank transfer), Gala pays the agent their cut, and the cut is taken off before the fee.
 */
class BookingAgentTest extends TestCase
{
    use BuildsBank, RefreshDatabase;

    private BankAccount $single;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBank();
        $this->client->update(['active' => false]);
        $this->operating->update(['active' => false]);
        $this->single = app(BankAccounts::class)->create(['name' => 'Gala current account', 'currency' => 'AED', 'type' => BankAccount::COMBINED, 'opening_balance' => '0', 'opening_date' => '2026-10-01'], $this->accountant);
    }

    private function agent(string $percent = '5'): Channel
    {
        return app(ChannelService::class)->createAgent(['name' => 'Agent X', 'agent_percent' => $percent, 'agent_payee' => 'Agent X'],
            UploadedFile::fake()->create('referral-agreement.pdf', 20, 'application/pdf'), $this->accountant);
    }

    /** A direct booking in Hostaway (no OTA commission), 2,000 rent + 300 cleaning + 60 Tourism Dirham = 2,360. */
    private function directBooking(int $id): Reservation
    {
        return $this->book($this->unit(), $id, ['channelId' => 2000, 'channelName' => 'direct'], [
            ['name' => 'baseRate', 'type' => 'price', 'title' => 'Base rate', 'total' => 2000],
            ['name' => 'cleaningFee', 'type' => 'fee', 'title' => 'Cleaning fee', 'total' => 300],
            ['name' => 'tourismFee', 'type' => 'tax', 'title' => 'Tourism Dirham', 'total' => 60],
        ]);
    }

    public function test_an_agent_booking_is_paid_in_full_by_bank_transfer_and_the_agent_is_paid_their_cut(): void
    {
        $agent = $this->agent();
        $this->assertSame(1, $agent->attachments()->count());

        $booking = $this->directBooking(7001);
        app(ChannelService::class)->assign($booking, $agent, $this->accountant);
        $booking->refresh();

        // 5% of the 2,360 the guest paid. The guest pays Gala the full amount, so nothing is deducted from the receipt.
        $this->assertSame($agent->id, $booking->channel_id);
        $this->assertSame('-118.00', $booking->lines->firstWhere('code.value', 'agent_commission')->amount);
        $this->assertSame('2360.00', $booking->expected_payout);

        // Like OTA commission, the cut comes off before the management fee: 2,000 − 118 = 1,882; 20% = 376.40.
        $fee = $this->proForma($booking, 'proforma_fee')->data()['fee'];
        $this->assertSame(['1882.00', '376.40', '118.00'], [$fee['fee_base'], $fee['net'], $fee['inputs']['agent_commission']]);

        // At the date of supply: Gala is owed 2,360 by the guest, owes the agent 118 and the landlord the rest.
        $this->at('2026-10-05 02:30');
        app(ProFormaService::class)->sync($booking);
        $this->assertSame(['2360.00', '-118.00'], [$this->gl('1100'), $this->gl('2450')]);

        // A Hostaway sync does not move the booking back to "direct".
        $this->directBooking(7001);
        $this->assertSame($agent->id, $booking->fresh()->channel_id);

        // The guest's bank transfer and the payment to the agent are both expected, and both match.
        $this->at('2026-10-20 09:00');
        $this->upload($this->single, '0.00', [
            ['2026-10-04', 'INWARD TRANSFER AMIRA GUEST', 'FT1', '2360.00'],
            ['2026-10-12', 'TRANSFER TO AGENT X', 'FT2', '-118.00'],
        ]);
        app(ExpectedMovements::class)->sync();

        $receipt = ExpectedMovement::where('reservation_id', $booking->id)->where('source', 'channel_payout')->sole();
        $commission = ExpectedMovement::where('reservation_id', $booking->id)->where('source', 'agent_commission')->sole();
        $this->assertSame(['2360.00', '118.00', 'out'], [$receipt->expected_net, $commission->expected_net, $commission->direction]);

        $this->matching()->confirm($this->line($this->single, '2360.00'), ['parts' => [['expected_id' => $receipt->id, 'amount' => 236000]]], $this->accountant);
        $this->matching()->confirm($this->line($this->single, '-118.00'), ['parts' => [['expected_id' => $commission->id, 'amount' => -11800]]], $this->accountant);

        $this->assertSame([ExpectedMovement::MATCHED, ExpectedMovement::MATCHED], [$receipt->fresh()->status, $commission->fresh()->status]);
        $this->assertSame(['0.00', '0.00', '2242.00'], [$this->gl('1100'), $this->gl('2450'), $this->gl($this->single->glCode())]);
    }

    public function test_the_agent_cut_is_a_channel_charge_on_the_owner_statement(): void
    {
        $agent = $this->agent('10');
        $booking = $this->directBooking(7002);
        app(ChannelService::class)->assign($booking, $agent, $this->accountant);

        $line = $booking->fresh()->lines->firstWhere('code.value', 'agent_commission');
        $this->assertSame('-236.00', $line->amount);

        // Changing the percentage reworks the bookings not invoiced yet.
        app(ChannelService::class)->update($agent, ['payout_basis' => 'check_in', 'payout_days' => 0, 'commission_vat_treatment' => 'undecided', 'agent_percent' => '5']);
        $this->assertSame('-118.00', $booking->fresh()->lines->firstWhere('code.value', 'agent_commission')->amount);

        // Taking the booking off the agent puts it back under Hostaway's channel, with no agent cut.
        app(ChannelService::class)->assign($booking->fresh(), null, $this->accountant);
        $booking->refresh();
        $this->assertSame('direct', $booking->channel->code);
        $this->assertNull($booking->lines->firstWhere('code.value', 'agent_commission'));
    }

    public function test_the_vat_on_the_agent_cut_is_its_own_accountant_question(): void
    {
        $agent = $this->agent();
        $questions = app(AccountantQuestions::class);
        $this->assertArrayHasKey('agent_commission_vat', $questions->definitions());

        // Answering the OTA question leaves the agents alone; the agent question sets the agents only.
        $questions->answer('ota_commission_vat', 'gala_reverse_charge', null, $this->owner);
        $this->assertSame('undecided', $agent->fresh()->commission_vat_treatment);
        $this->assertSame('gala_reverse_charge', Channel::where('code', 'airbnb')->value('commission_vat_treatment'));

        $questions->answer('agent_commission_vat', 'landlord', null, $this->owner);
        $this->assertSame('landlord', $agent->fresh()->commission_vat_treatment);
        $this->assertSame('gala_reverse_charge', Channel::where('code', 'airbnb')->value('commission_vat_treatment'));

        // A new agent takes the answer already given.
        $second = app(ChannelService::class)->createAgent(['name' => 'Agent Y', 'agent_percent' => '3'], null, $this->accountant);
        $this->assertSame('landlord', $second->commission_vat_treatment);
        $this->assertSame(1, AccountantQuestion::where('key', 'agent_commission_vat')->count());
    }

    public function test_only_an_agent_can_be_assigned_and_the_percentage_is_checked(): void
    {
        $booking = $this->directBooking(7003);

        try {
            app(ChannelService::class)->assign($booking, Channel::where('code', 'airbnb')->sole(), $this->accountant);
            $this->fail('An OTA was assigned by hand.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('booking agent', collect($e->errors())->flatten()->implode(' '));
        }

        $this->expectException(ValidationException::class);
        app(ChannelService::class)->createAgent(['name' => 'Agent Z', 'agent_percent' => '75'], null, $this->accountant);
    }
}
