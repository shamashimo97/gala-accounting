<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use App\Models\ChannelMapping;
use App\Services\MasterData\ChannelResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ChannelController extends Controller
{
    public function index(): View
    {
        return view('channels.index', ['channels' => Channel::with('mappings')->orderBy('sort')->get()]);
    }

    /** When the channel pays, and whose VAT return its commission belongs on. */
    public function update(Request $request, Channel $channel): RedirectResponse
    {
        $channel->update($request->validate([
            'payout_basis' => ['required', Rule::in(['check_in', 'check_out'])],
            'payout_days' => ['required', 'integer', 'min:0', 'max:120'],
            'commission_vat_treatment' => ['required', Rule::in(array_keys(Channel::COMMISSION_VAT))],
        ]));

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

    public function destroyMapping(ChannelMapping $mapping): RedirectResponse
    {
        $mapping->delete();

        return back()->with('status', 'Channel mapping removed. Unmapped Hostaway channels fall under "Other".');
    }
}
