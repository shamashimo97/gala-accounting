<?php

namespace App\Services\MasterData;

use App\Models\Channel;
use App\Models\ChannelMapping;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Channel settings: when a channel pays, and whose VAT return its commission belongs on. */
class ChannelService
{
    public function update(Channel $channel, array $input): Channel
    {
        $channel->update(Validator::make($input, [
            'payout_basis' => ['required', Rule::in(['check_in', 'check_out'])],
            'payout_days' => ['required', 'integer', 'min:0', 'max:120'],
            'commission_vat_treatment' => ['required', Rule::in(array_keys(Channel::COMMISSION_VAT))],
        ])->validate());

        return $channel;
    }

    public function removeMapping(ChannelMapping $mapping): void
    {
        $mapping->delete();
    }
}
