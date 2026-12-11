<?php

namespace App\Services\MasterData;

use App\Models\Channel;
use App\Models\ChannelMapping;
use Illuminate\Validation\ValidationException;

/** Maps Hostaway's channelId / channelName to one of our channels, through admin-editable mappings. */
class ChannelResolver
{
    public function resolve(?int $hostawayChannelId, ?string $hostawayChannelName = null): Channel
    {
        $name = $this->normalise($hostawayChannelName);

        $mapping = ($hostawayChannelId !== null ? ChannelMapping::where('hostaway_channel_id', $hostawayChannelId)->first() : null)
            ?? ($name !== null ? ChannelMapping::where('hostaway_channel_name', $name)->first() : null);

        return $mapping?->channel ?? Channel::where('code', 'other')->firstOrFail();
    }

    /** Add or move a mapping. Either an ID, a name, or both. */
    public function map(Channel $channel, ?int $hostawayChannelId, ?string $hostawayChannelName): ChannelMapping
    {
        $name = $this->normalise($hostawayChannelName);

        if ($hostawayChannelId === null && $name === null) {
            throw ValidationException::withMessages(['hostaway_channel_id' => 'Enter a Hostaway channel ID, a channel name, or both.']);
        }

        $mapping = ($hostawayChannelId !== null ? ChannelMapping::where('hostaway_channel_id', $hostawayChannelId)->first() : null)
            ?? ($name !== null ? ChannelMapping::where('hostaway_channel_name', $name)->first() : null)
            ?? new ChannelMapping;

        $mapping->fill([
            'channel_id' => $channel->id,
            'hostaway_channel_id' => $hostawayChannelId ?? $mapping->hostaway_channel_id,
            'hostaway_channel_name' => $name ?? $mapping->hostaway_channel_name,
        ])->save();

        return $mapping;
    }

    private function normalise(?string $name): ?string
    {
        $name = mb_strtolower(trim((string) $name));

        return $name === '' ? null : $name;
    }
}
