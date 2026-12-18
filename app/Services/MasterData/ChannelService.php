<?php

namespace App\Services\MasterData;

use App\Enums\AttachmentType;
use App\Models\AccountantQuestion;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\ChannelMapping;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Documents\ProFormaService;
use App\Services\Hostaway\ReservationImporter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Channel settings: when a channel pays, whose VAT return its commission belongs on, and booking agents. */
class ChannelService
{
    public function __construct(private AttachmentService $attachments) {}

    public function update(Channel $channel, array $input): Channel
    {
        $rules = [
            'payout_basis' => ['required', Rule::in(array_keys(Channel::PAYOUT_BASES))],
            'payout_days' => ['required', 'integer', 'min:0', 'max:120'],
            'commission_vat_treatment' => ['required', Rule::in(array_keys(Channel::COMMISSION_VAT))],
        ];
        if ($channel->isAgent()) {
            $rules += $this->agentRules();
        }

        $data = Validator::make($input, $rules)->validate();
        $before = $channel->only(['agent_percent', 'agent_payee']);
        $channel->update(array_intersect_key($data, $rules));

        if ($channel->isAgent() && (string) $before['agent_percent'] !== (string) $channel->agent_percent) {
            AuditLog::record('channel.agent_percent_changed', $channel, $before, $channel->only(['agent_percent', 'agent_payee']));
            $this->rederive($channel);
        }

        return $channel;
    }

    /**
     * A booking agent with a referral agreement: a channel of its own that behaves like an OTA (disclosed
     * agent, cut taken before the management fee), except that the guest pays Gala and Gala pays the agent.
     */
    public function createAgent(array $input, ?UploadedFile $agreement, User $by): Channel
    {
        $data = Validator::make($input, ['name' => ['required', 'string', 'max:100']] + $this->agentRules())->validate();

        $code = 'agent-'.Str::slug($data['name']);
        if (Channel::where('code', $code)->exists()) {
            throw ValidationException::withMessages(['name' => "There is already a channel called {$data['name']}."]);
        }

        return DB::transaction(function () use ($data, $code, $agreement) {
            $channel = Channel::create([
                'code' => mb_substr($code, 0, 30), 'name' => $data['name'], 'kind' => Channel::AGENT, 'sort' => (int) Channel::max('sort') + 1,
                'agent_percent' => $data['agent_percent'], 'agent_payee' => $data['agent_payee'] ?? null,
                // The guest pays Gala directly, around check-in, like a direct booking.
                'payout_basis' => 'check_in', 'payout_days' => 0,
                'commission_vat_treatment' => AccountantQuestion::where('key', 'agent_commission_vat')->value('answer') ?? 'undecided',
            ]);
            if ($agreement) {
                $this->attachments->store($agreement, $channel, AttachmentType::ReferralAgreement);
            }
            AuditLog::record('channel.agent_created', $channel, [], $channel->only(['name', 'agent_percent', 'agent_payee']));

            return $channel;
        });
    }

    public function addAgreement(Channel $channel, UploadedFile $agreement): void
    {
        if (! $channel->isAgent()) {
            throw ValidationException::withMessages(['agreement' => 'Only a booking agent has a referral agreement.']);
        }
        $this->attachments->store($agreement, $channel, AttachmentType::ReferralAgreement);
    }

    /**
     * Put a booking under an agent (or back under the channel Hostaway gives). Hostaway shows an agent's
     * booking as a direct one; once assigned here, a sync keeps the agent. Not after the tax invoices.
     */
    public function assign(Reservation $reservation, ?Channel $channel, User $by): Reservation
    {
        if ($reservation->documents()->liveInvoices()->exists()) {
            throw ValidationException::withMessages(['channel_id' => 'The tax invoices for this booking are issued. Credit them first, then change the channel.']);
        }
        if ($channel !== null && ! $channel->isAgent()) {
            throw ValidationException::withMessages(['channel_id' => 'Pick a booking agent, or "As Hostaway says".']);
        }

        return DB::transaction(function () use ($reservation, $channel, $by) {
            $before = $reservation->channel_id;
            $reservation->update($channel
                ? ['channel_id' => $channel->id, 'channel_assigned_by' => $by->id, 'channel_assigned_at' => now()]
                : ['channel_id' => app(ChannelResolver::class)->resolve($reservation->hostaway_channel_id, $reservation->hostaway_channel_name)->id,
                    'channel_assigned_by' => null, 'channel_assigned_at' => null]);

            app(ReservationImporter::class)->rederive($reservation->refresh());
            // New pro formas at the new amounts (and the ledger with them).
            app(ProFormaService::class)->sync($reservation->refresh());

            AuditLog::record('reservation.channel_assigned', $reservation, ['channel_id' => $before], ['channel_id' => $reservation->channel_id]);

            return $reservation;
        });
    }

    public function removeMapping(ChannelMapping $mapping): void
    {
        $mapping->delete();
    }

    private function agentRules(): array
    {
        return [
            'agent_percent' => ['required', 'numeric', 'min:0', 'max:50', 'decimal:0,2'],
            'agent_payee' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** A new percentage applies to the agent's bookings that are not invoiced yet. */
    private function rederive(Channel $channel): void
    {
        $importer = app(ReservationImporter::class);
        Reservation::where('channel_id', $channel->id)->whereDoesntHave('documents', fn ($q) => $q->liveInvoices())
            ->each(function (Reservation $r) use ($importer) {
                $importer->rederive($r);
                app(ProFormaService::class)->sync($r);
            });
    }
}
