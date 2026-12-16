<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use App\Models\ChannelMapping;
use App\Models\Reservation;
use App\Services\MasterData\ChannelResolver;
use App\Services\MasterData\ChannelService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ChannelController extends Controller
{
    public function index(): View
    {
        return view('channels.index', ['channels' => Channel::with(['mappings', 'attachments' => fn ($q) => $q->current()])->orderBy('sort')->get()]);
    }

    /** A booking agent with a referral agreement, set up as a channel of its own. */
    public function storeAgent(Request $request, ChannelService $channels): RedirectResponse
    {
        $request->validate(['agreement' => ['nullable', 'file']]);
        $channel = $channels->createAgent($request->only(['name', 'agent_percent', 'agent_payee']), $request->file('agreement'), $request->user());

        return back()->with('status', "{$channel->name} added as a booking agent. Put a booking under them from its reservation page, or map their Hostaway channel here.");
    }

    public function storeAgreement(Request $request, Channel $channel, ChannelService $channels): RedirectResponse
    {
        $request->validate(['agreement' => ['required', 'file']]);
        $channels->addAgreement($channel, $request->file('agreement'));

        return back()->with('status', "Referral agreement saved on {$channel->name}.");
    }

    /** Put a booking under a booking agent, or back under the channel Hostaway gives. */
    public function assign(Request $request, Reservation $reservation, ChannelService $channels): RedirectResponse
    {
        $data = $request->validate(['channel_id' => ['nullable', 'integer', Rule::exists('channels', 'id')]]);
        $channels->assign($reservation, filled($data['channel_id'] ?? null) ? Channel::findOrFail($data['channel_id']) : null, $request->user());

        return back()->with('status', "Booking is now under {$reservation->fresh()->channel->name}.");
    }

    /** When the channel pays, and whose VAT return its commission belongs on. */
    public function update(Request $request, Channel $channel, ChannelService $channels): RedirectResponse
    {
        $channels->update($channel, $request->only(['payout_basis', 'payout_days', 'commission_vat_treatment', 'agent_percent', 'agent_payee']));

        return back()->with('status', "{$channel->name} updated.");
    }

    public function storeMapping(Request $request, ChannelResolver $resolver): RedirectResponse
    {
        $data = $request->validate([
            'channel_id' => ['required', 'integer', Rule::exists('channels', 'id')],
            'hostaway_channel_id' => ['nullable', 'integer', 'min:1'],
            'hostaway_channel_name' => ['nullable', 'string', 'max:255'],
        ]);

        $resolver->map(
            Channel::findOrFail($data['channel_id']),
            isset($data['hostaway_channel_id']) ? (int) $data['hostaway_channel_id'] : null,
            $data['hostaway_channel_name'] ?? null,
        );

        return back()->with('status', 'Channel mapping saved.');
    }

    public function destroyMapping(ChannelMapping $mapping, ChannelService $channels): RedirectResponse
    {
        $channels->removeMapping($mapping);

        return back()->with('status', 'Channel mapping removed. Unmapped Hostaway channels fall under "Other".');
    }
}
