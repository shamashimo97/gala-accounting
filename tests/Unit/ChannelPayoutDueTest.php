<?php

namespace Tests\Unit;

use App\Models\Channel;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class ChannelPayoutDueTest extends TestCase
{
    private function due(string $basis, int $days, string $in, string $out): string
    {
        return Channel::payoutDueFor(new Channel(['payout_basis' => $basis, 'payout_days' => $days]), CarbonImmutable::parse($in), CarbonImmutable::parse($out))->toDateString();
    }

    public function test_each_channel_is_due_by_its_own_rule(): void
    {
        // Airbnb: the day after check-in.
        $this->assertSame('2026-10-06', $this->due('check_in', 1, '2026-10-05', '2026-10-09'));
        // Booking.com: the Thursday after check-out (Fri 9 Oct -> Thu 15 Oct; a Thursday check-out waits a week).
        $this->assertSame('2026-10-15', $this->due('check_out_thursday', 0, '2026-10-05', '2026-10-09'));
        $this->assertSame('2026-10-15', $this->due('check_out_thursday', 0, '2026-10-05', '2026-10-08'));
        // Expedia: about 30 days after check-out.
        $this->assertSame('2026-11-08', $this->due('check_out', 30, '2026-10-05', '2026-10-09'));
        // No channel: 35 days after check-out.
        $this->assertSame('2026-11-13', Channel::payoutDueFor(null, CarbonImmutable::parse('2026-10-05'), CarbonImmutable::parse('2026-10-09'))->toDateString());
    }
}
