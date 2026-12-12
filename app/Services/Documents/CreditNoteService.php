<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\Reservation;
use App\Services\DiscrepancyService;
use App\Services\Ledger\ReservationLedger;
use App\Services\Settings;
use App\Support\Dubai;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * [RULE] A tax invoice is never edited or deleted. When a reservation changes after conversion, its
 * invoices are credited in full with credit notes from their own gapless series ({LL}-CN-000001,
 * GG-{LL}-CN-000001, master GG-CN-{year}-000001), dated today. If the booking still has revenue, a new
 * pro forma is drafted from the current data and converts in the next conversion run.
 */
class CreditNoteService
{
    public function __construct(
        private DocumentIssuer $issuer,
        private SerialAllocator $serials,
        private InvoiceReadiness $readiness,
        private ProFormaService $proFormas,
        private DiscrepancyService $discrepancies,
        private Settings $settings,
        private ReservationLedger $ledger,
    ) {}

    /** @return list<Document> the credit notes issued */
    public function creditAndReissue(Reservation $reservation, ?string $reason): array
    {
        $reason = trim((string) $reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give the reason for the credit note. It is printed on the document.']);
        }

        $today = Dubai::today()->toDateString();

        $creditNotes = DB::transaction(function () use ($reservation, $reason, $today) {
            $this->serials->lock();

            $invoices = Document::where('reservation_id', $reservation->id)->liveInvoices()->with('landlord')->orderBy('id')->get();

            if ($invoices->isEmpty()) {
                throw ValidationException::withMessages(['reason' => 'This reservation has no tax invoice to credit.']);
            }

            if ($locks = $this->readiness->lockBlockers($today, $invoices->first()->landlord_id)) {
                throw ValidationException::withMessages(['reason' => implode(' ', array_column($locks, 'label')).'. A credit note is dated today, so today\'s period must be open.']);
            }

            $issued = [];

            foreach ($invoices as $invoice) {
                $type = $invoice->type->creditNoteType();
                $code = $invoice->landlord->code;
                $year = substr($today, 0, 4);
                $master = null;

                if ($type === DocumentType::CreditNoteGuest) {
                    $series = "{$code}-CN";
                    $number = $this->serials->next($series);
                    $serial = sprintf('%s-%06d', $series, $number);
                } else {
                    $master = sprintf('GG-CN-%s-%06d', $year, $masterNumber = $this->serials->next("GG-CN-{$year}"));

                    [$series, $number, $serial] = $this->settings->get('serial_scheme_gala') === 'global'
                        ? ["GG-CN-{$year}", $masterNumber, $master]
                        : ["GG-{$code}-CN", $n = $this->serials->next("GG-{$code}-CN"), sprintf('GG-%s-CN-%06d', $code, $n)];
                }

                $payload = $invoice->data();
                $payload['credit'] = [
                    'credits_serial' => $invoice->serial,
                    'credits_master_serial' => $invoice->master_serial,
                    'credits_issue_date' => $invoice->issue_date->format('Y-m-d'),
                    'reason' => $reason,
                ];
                $payload['payment'] = null;

                $issued[] = $this->issuer->issue($type, $payload, [
                    'series' => $series, 'number' => $number, 'serial' => $serial, 'master_serial' => $master,
                    'status' => Document::ISSUED,
                    'reservation_id' => $invoice->reservation_id,
                    'landlord_id' => $invoice->landlord_id,
                    'property_id' => $invoice->property_id,
                    'fee_agreement_id' => $invoice->fee_agreement_id,
                    'reservation_snapshot_id' => $invoice->reservation_snapshot_id,
                    'credits_document_id' => $invoice->id,
                    'issue_date' => $today,
                    'reason' => mb_substr($reason, 0, 255),
                    'issued_by' => auth()->id(),
                ]);
            }

            // S11: everything posted for the reservation is reversed on the credit note date.
            $this->ledger->credited($reservation, $issued);

            return $issued;
        }, 3);

        $serials = implode(', ', array_map(fn (Document $d) => $d->serial, $creditNotes));
        $this->discrepancies->clear('changed_after_conversion', $reservation, "Credit note(s) {$serials} issued: {$reason}");
        $this->proFormas->sync($reservation);

        return $creditNotes;
    }
}
