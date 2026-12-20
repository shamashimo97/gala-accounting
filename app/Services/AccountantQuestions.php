<?php

namespace App\Services;

use App\Models\AccountantQuestion;
use App\Models\Channel;
use App\Models\Discrepancy;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Hostaway\ReservationImporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Open tax questions for the accountant (Owner, 2026-12-16). Each question either drives a setting, the
 * VAT treatment of OTA commission on every channel, or is recorded only. Answering applies it at once,
 * so bookings waiting on the answer move on at the next pro forma and conversion run.
 */
class AccountantQuestions
{
    public function __construct(private Settings $settings) {}

    /** @return array<string, array<string, mixed>> */
    public function definitions(): array
    {
        $setting = fn (string $key) => $this->settings->definitions()[$key]['options'];

        return [
            'expedia_uplift' => [
                'topic' => 'Expedia',
                'question' => 'Expedia charges the guest 12% on top of the rent, cleaning fee and Tourism Dirham. What is that 12%?',
                'context' => 'Hostaway gives no breakdown of it. Example: 633.93 rent + 150.00 cleaning + 30.00 Tourism Dirham = 813.93, and the guest paid 911.60 (813.93 × 1.12). '
                    .'If it includes VAT and the owner is not VAT-registered, the next question decides where that VAT goes.',
                'target' => ['setting' => 'expedia_uplift_treatment'],
                'options' => $setting('expedia_uplift_treatment'),
                'recommended' => 'vat_and_municipality',
                'affects' => fn () => Reservation::where('breakdown_status', Reservation::BREAKDOWN_FLAGGED)->where('hostaway_channel_name', 'like', '%expedia%')->count().' Expedia booking(s) waiting',
            ],
            'unregistered_vat' => [
                'topic' => 'VAT',
                'question' => 'Booking.com charged guests 5% VAT on units whose owner is not VAT-registered. Who does that VAT belong to?',
                'context' => 'The owner cannot issue a tax invoice with VAT. Either the amount goes to the owner as part of the rent (the invoice shows no VAT), '
                    .'or Gala Guests declares it on its own return.',
                'target' => ['setting' => 'unregistered_vat_collected'],
                'options' => $setting('unregistered_vat_collected'),
                'recommended' => null,
                'affects' => fn () => Discrepancy::active()->where('type', 'guest_vat_mismatch')->count().' booking(s) waiting',
            ],
            'ota_commission_vat' => [
                'topic' => 'VAT',
                'question' => 'The commission Airbnb, Booking.com, Expedia and the other channels keep: whose service is it for VAT?',
                'context' => 'If it is a service to Gala Guests, Gala accounts for reverse-charge VAT on it. The answer applies to every channel; a single channel can still be changed on the Channels screen.',
                'target' => ['channels' => 'commission_vat_treatment', 'agents' => false],
                'options' => array_diff_key(Channel::COMMISSION_VAT, ['undecided' => true]),
                'recommended' => null,
                'affects' => fn () => Channel::where('kind', '!=', Channel::AGENT)->where('commission_vat_treatment', 'undecided')->count().' channel(s) not decided',
            ],
            'agent_commission_vat' => [
                'topic' => 'VAT',
                'question' => 'A booking agent (referral agreement) sells a stay as a disclosed agent, like an OTA. The guest pays Gala Guests in full and Gala then pays the agent a percentage. Whose service is the agent\'s cut for VAT?',
                'context' => 'Today it is treated exactly like OTA commission: a channel charge on the landlord\'s statement, taken off before the management fee, and on no VAT return until this is answered. '
                    .'Say in the note whether the agent should give Gala a tax invoice (if the agent is VAT-registered).',
                'target' => ['channels' => 'commission_vat_treatment', 'agents' => true],
                'options' => array_diff_key(Channel::COMMISSION_VAT, ['undecided' => true]),
                'recommended' => null,
                'affects' => fn () => Channel::where('kind', Channel::AGENT)->where('commission_vat_treatment', 'undecided')->count().' agent(s) not decided',
            ],
            'guest_vat_rule' => [
                'topic' => 'VAT',
                'question' => 'For a VAT-registered owner (Haya PMG), how is VAT on the guest invoice worked out?',
                'context' => 'Tourism Dirham and municipality fees never carry VAT. Where the channel charged no VAT on cleaning, cleaning carries none.',
                'target' => ['setting' => 'guest_vat_rule'],
                'options' => $setting('guest_vat_rule'),
                'recommended' => 'hostaway_line_else_inclusive',
            ],
            'date_of_supply' => [
                'topic' => 'VAT',
                'question' => 'Which date is the date of supply for a stay?',
                'context' => 'A pro forma converts to a tax invoice 14 days after this date.',
                'target' => ['setting' => 'date_of_supply_rule'],
                'options' => $setting('date_of_supply_rule'),
                'recommended' => 'check_in',
            ],
            'cleaning_fee' => [
                'topic' => 'Cleaning',
                'question' => 'Gala Guests keeps the guest\'s cleaning fee and pays the cleaning company. May Gala keep it without charging VAT on it?',
                'context' => 'Today the fee is the owner\'s revenue on the guest invoice, and Gala recovers it from client money at conversion, with no VAT and no invoice line.',
                'target' => ['setting' => 'cleaning_fee_treatment'],
                'options' => $setting('cleaning_fee_treatment'),
                'recommended' => 'gala_recovers',
            ],
            'fee_base_guest_vat' => [
                'topic' => 'Management fee',
                'question' => 'For a VAT-registered owner, is the guest VAT part of the amount Gala\'s fee is calculated on?',
                'context' => 'Only matters for owners whose guest invoices carry VAT (Haya PMG today).',
                'target' => ['setting' => 'fee_base_guest_vat'],
                'options' => $setting('fee_base_guest_vat'),
                'recommended' => 'exclude',
            ],
            'faf_codes' => [
                'topic' => 'FTA',
                'question' => 'Are the tax codes used for the FTA audit file (FAF) right?',
                'context' => 'SR-DXB for standard-rated supplies in Dubai, OS for out of scope (Tourism Dirham, municipality fee). The full table is under VAT.',
                'target' => null,
                'options' => ['confirmed' => 'Yes, the codes are right', 'changes' => 'Some need changing (say which in the note)'],
                'recommended' => null,
            ],
            'dtcm_waived_collected' => [
                'topic' => 'Tourism Dirham',
                'question' => 'DTCM waived Tourism Dirham for August to November 2026, but guests may still have been charged it on some bookings. Where does that money go?',
                'context' => 'It sits in 2100 Govt Fees Payable as owed to DTCM. Mazen (2026-12-19): Aug–Nov were waived, December was paid by card. '
                    .'The Tourism Dirham screen shows how much was collected in each waived month. Say whether it is refunded to guests, kept by the owner as rent, or kept by Gala Guests (and with what VAT).',
                'target' => null,
                'options' => ['refund_guests' => 'Refund it to the guests', 'owner_rent' => 'It belongs to the owner as part of the rent', 'gala_income' => 'Gala Guests keeps it as income'],
                'recommended' => null,
            ],
            'input_vat_late_claim' => [
                'topic' => 'VAT',
                'question' => 'Input VAT on a supplier invoice that was not claimed in the period it was received or the next one: voluntary disclosure, or corrected in the next return?',
                'context' => 'The expense register keeps such VAT out of Box 9 and lists it as "needs a voluntary disclosure" (FTA rule: recover in the period the invoice is received or the next one). '
                    .'Errors of AED 10,000 or less may be corrected in the next return instead. Say how Gala should handle them.',
                'target' => null,
                'options' => ['voluntary_disclosure' => 'Always a voluntary disclosure', 'next_return_if_small' => 'Next return adjustment if AED 10,000 or less, else voluntary disclosure'],
                'recommended' => 'next_return_if_small',
            ],
            'foreign_saas_reverse_charge' => [
                'topic' => 'VAT',
                'question' => 'Gala pays foreign software suppliers monthly (Hostaway, PriceLabs). Does UAE reverse charge VAT apply to them?',
                'context' => 'Mazen (2026-12-16): they charge their own foreign VAT, so UAE VAT is not applicable; they are booked as out of scope. '
                    .'If Gala is VAT-registered, UAE law normally treats services bought from abroad as reverse charge (5% output and input VAT, net nil). Say which.',
                'target' => null,
                'options' => ['out_of_scope' => 'Out of scope is right', 'reverse_charge' => 'Reverse charge applies (rebook as reverse charge)'],
                'recommended' => null,
            ],
            'guest_surcharge_treatment' => [
                'topic' => 'VAT',
                'question' => 'Guests often pay more than the Hostaway total: about 5.26% on some bank transfers and 8–14% through Nomod / Tabby payment links. How should that surcharge be booked?',
                'context' => 'Mazen (2026-12-20): hold it for the accountant. Until answered it sits on 2470 Guest Surcharges Held (a liability), outside owner revenue, the management fee base and VAT. '
                    .'Examples: Matthew Harris paid 11,000 for a 10,450 stay; Vitalii Antonenko paid 12,300 by Nomod for 11,304.73. Gala pays the processor fees.',
                'target' => null,
                'options' => ['gala_income_vat' => 'Gala income (card surcharge), with 5% output VAT', 'owner_revenue' => 'Part of the stay: owner revenue and fee base', 'other' => 'Other (explain in the note)'],
                'recommended' => 'gala_income_vat',
            ],
        ];
    }

    /** The questions with their answer rows, open ones first, in the order above. */
    public function all(): array
    {
        $rows = AccountantQuestion::with('answeredBy')->get()->keyBy('key');
        $position = 0;

        return collect($this->definitions())->map(function (array $definition, string $key) use ($rows, &$position) {
            $row = $rows[$key] ?? null;

            return [
                ...$definition,
                'key' => $key,
                'position' => $position++,
                'answer' => $row?->answer,
                'answer_note' => $row?->answer_note,
                'answered_by' => $row?->answeredBy?->name,
                'answered_at' => $row?->answered_at,
                'current' => $this->current($definition['target']),
                'affects' => isset($definition['affects']) ? ($definition['affects'])() : null,
            ];
        })->sortBy(fn ($q) => [$q['answer'] !== null ? 1 : 0, $q['position']])->values()->all();
    }

    public function openCount(): int
    {
        return count(array_diff(array_keys($this->definitions()), AccountantQuestion::whereNotNull('answer')->pluck('key')->all()));
    }

    public function answer(string $key, string $answer, ?string $note, User $by): AccountantQuestion
    {
        $definition = $this->definitions()[$key] ?? throw ValidationException::withMessages(['answer' => 'Unknown question.']);

        if (! array_key_exists($answer, $definition['options'])) {
            throw ValidationException::withMessages(['answer' => 'Pick one of the answers.']);
        }

        return DB::transaction(function () use ($key, $answer, $note, $by, $definition) {
            $target = $definition['target'];

            if (isset($target['setting'])) {
                $this->settings->set($target['setting'], $answer);
            } elseif (isset($target['channels'])) {
                $this->channels($target)->each(fn (Channel $c) => $c->update([$target['channels'] => $answer]));
            }

            // The Expedia answer changes how those bookings break down: work them out again from Hostaway's data.
            if ($key === 'expedia_uplift') {
                $importer = app(ReservationImporter::class);
                Reservation::where('hostaway_channel_name', 'like', '%expedia%')->each(fn (Reservation $r) => $importer->rederive($r));
            }

            $row = AccountantQuestion::firstOrNew(['key' => $key]);
            $row->fill(['answer' => $answer, 'answer_note' => filled($note) ? $note : null, 'answered_by' => $by->id, 'answered_at' => now()])->save();

            return $row;
        });
    }

    /** The channels a channel question is about: booking agents, or every other channel. */
    private function channels(array $target)
    {
        return Channel::query()->when(isset($target['agents']), fn ($q) => $target['agents']
            ? $q->where('kind', Channel::AGENT)
            : $q->where('kind', '!=', Channel::AGENT))->get();
    }

    private function current(?array $target): ?string
    {
        if (isset($target['setting'])) {
            return (string) $this->settings->get($target['setting']);
        }
        if (isset($target['channels'])) {
            $values = $this->channels($target)->pluck($target['channels'])->unique();

            return $values->count() === 1 ? $values->first() : null;
        }

        return null;
    }
}
