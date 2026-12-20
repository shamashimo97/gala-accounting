<?php

namespace App\Services\Vat;

use App\Enums\AttachmentType;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Landlord;
use App\Models\PeriodLock;
use App\Models\User;
use App\Models\VatAdjustment;
use App\Models\VatReturn;
use App\Services\Documents\DocumentPdf;
use App\Services\Ledger\JournalPairService as J;
use App\Services\Ledger\LedgerReports;
use App\Services\MasterData\AttachmentService;
use App\Services\PeriodLocks;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The life of a VAT return: draft → reviewed → ready to file → filed → paid.
 *
 * Nothing here talks to the FTA. A person files on EmaraTax and pays; this records that it was done,
 * freezes what was filed, closes the VAT accounts into VAT Control and locks the period.
 *
 * [RULE] Filing a quarter locks it. A filed return is never edited and its period is never unlocked
 * from here; later errors go through the next return's adjustment column or a voluntary disclosure.
 */
class VatFilingService
{
    private const VAT_ACCOUNTS = ['2200', '2210', '1300', '1310', '1320', '2300'];

    public function __construct(
        private VatReturnBuilder $builder,
        private J $journals,
        private PeriodLocks $locks,
        private LedgerReports $reports,
        private AttachmentService $attachments,
        private DocumentPdf $pdf,
    ) {}

    /** The working record of a return; created the first time someone opens the period. */
    public function record(string $period, ?Landlord $landlord = null): VatReturn
    {
        $q = $this->builder->period($period, $landlord);

        return VatReturn::firstOrCreate(
            ['entity_type' => $landlord ? VatReturn::LANDLORD : VatReturn::GALA, 'landlord_id' => $landlord?->id, 'period' => $period],
            ['from_date' => $q['from']->toDateString(), 'to_date' => $q['to']->toDateString(), 'due_date' => $q['due']->toDateString(), 'status' => VatReturn::DRAFT],
        );
    }

    /** The figures as they stand now, rebuilt from source. */
    public function figures(VatReturn $return): array
    {
        $figures = $return->entity_type === VatReturn::GALA
            ? $this->builder->build($return->period)
            : $this->builder->buildForLandlord($return->landlord, $return->period);

        return ['refund_requested' => $return->refund_requested] + $figures;
    }

    /**
     * The accountant's sign-off. [RULE] Every box of the form that carries a figure must be confirmed
     * by the accountant against the figures as they stand now.
     */
    public function markReviewed(VatReturn $return, User $by, ?string $note = null): VatReturn
    {
        $this->expect($return, [VatReturn::DRAFT], 'Only a draft return can be marked as reviewed.');
        $this->assertGalaMayFile($return);
        $this->assertBoxesConfirmed($return);

        $return->update(['status' => VatReturn::REVIEWED, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => filled($note) ? mb_substr(trim($note), 0, 5000) : null]);
        AuditLog::record('vat_return.signed_off', $return, meta: ['period' => $return->period, 'entity' => $return->landlord?->code ?? 'gala', 'by' => $by->name]);

        return $return;
    }

    private function assertBoxesConfirmed(VatReturn $return): void
    {
        $open = app(VatAccountantReview::class)->outstanding($return, $this->figures($return));
        if ($open !== []) {
            throw ValidationException::withMessages(['confirm' => 'The accountant has not confirmed '.(count($open) === 1 ? 'Box ' : 'Boxes ').implode(', ', $open).' against the current figures.']);
        }
    }

    /** [RULE] A return whose tie-out fails cannot become ready to file. */
    public function markReady(VatReturn $return, User $by): VatReturn
    {
        $this->expect($return, [VatReturn::REVIEWED], 'A return is reviewed first, then marked ready to file.');
        $this->assertGalaMayFile($return);

        $figures = $this->figures($return);
        $problems = [];

        if (Dubai::today()->toDateString() <= $figures['to']) {
            $problems[] = 'The period has not ended yet ('.$return->to_date->format('d M Y').').';
        }
        $open = app(VatAccountantReview::class)->outstanding($return, $figures);
        if ($open !== []) {
            $problems[] = 'The figures of '.(count($open) === 1 ? 'Box ' : 'Boxes ').implode(', ', $open).' changed after the accountant confirmed them, or were never confirmed.';
        }
        if (! preg_match('/^\d{15}$/', (string) $figures['taxable_person']['trn'])) {
            $problems[] = 'The TRN of '.$figures['taxable_person']['name'].' is missing or is not 15 digits.';
        }
        foreach ($figures['tie_out'] as $tie) {
            if (! $tie['ok']) {
                $problems[] = 'Tie-out fails: '.$tie['label'].($tie['return'] !== null ? " (return {$tie['return']}, ledger {$tie['ledger']})." : ': '.implode('; ', array_slice($tie['problems'], 0, 3)).'.');
            }
        }
        if ($problems !== []) {
            throw ValidationException::withMessages(['status' => $problems]);
        }

        $return->update(['status' => VatReturn::READY, 'ready_by' => $by->id, 'ready_at' => now(), 'figures_hash' => $this->builder->figuresHash($figures)]);

        return $return;
    }

    /** Back to draft, at any point before filing. */
    public function reopen(VatReturn $return): VatReturn
    {
        $this->expect($return, [VatReturn::REVIEWED, VatReturn::READY], 'Only a reviewed or ready return goes back to draft. A filed return is never reopened.');
        $return->update(['status' => VatReturn::DRAFT, 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null, 'ready_by' => null, 'ready_at' => null, 'figures_hash' => null]);

        return $return;
    }

    /**
     * Record that the return was filed on EmaraTax. Freezes the payload and the PDF, closes output and
     * input VAT into VAT Control, and locks the months of the period.
     */
    public function recordFiling(VatReturn $return, array $input, ?UploadedFile $acknowledgment, User $by): VatReturn
    {
        $this->expect($return, [VatReturn::READY], 'Only a return that is ready to file can be recorded as filed.');
        $today = Dubai::today()->toDateString();

        $data = Validator::make($input + ['acknowledgment' => $acknowledgment], [
            'fta_reference' => ['required', 'string', 'max:100'],
            'filed_on' => ['required', 'date_format:Y-m-d', 'after:'.$return->to_date->format('Y-m-d'), 'before_or_equal:'.$today],
            'refund_requested' => ['nullable', 'boolean'],
            'acknowledgment' => ['required', 'file', 'extensions:pdf', 'max:'.AttachmentService::MAX_KILOBYTES],
        ], [
            'acknowledgment.required' => 'Upload the FTA acknowledgment (PDF). A return is not recorded as filed without it.',
            'fta_reference.required' => 'Enter the FTA submission reference number.',
            'filed_on.after' => 'The filing date is after the period has ended.',
        ])->validate();

        $figures = ['refund_requested' => (bool) ($data['refund_requested'] ?? false)] + $this->figures($return);

        // Something was posted, credited or adjusted after the return was marked ready: it is reviewed again.
        if ($this->builder->figuresHash($figures) !== $return->figures_hash || ! $figures['ok']) {
            $this->reopen($return);

            throw ValidationException::withMessages(['status' => 'The figures changed after this return was marked ready to file. It is back in draft: review it again.']);
        }

        $payable = Money::fils($figures['totals']['14']['vat']);
        if ($figures['refund_requested'] && $payable >= 0) {
            throw ValidationException::withMessages(['refund_requested' => 'A refund can only be requested when Box 14 shows excess recoverable tax.']);
        }

        return DB::transaction(function () use ($return, $data, $figures, $payable, $acknowledgment, $by) {
            $closing = $return->entity_type === VatReturn::GALA ? $this->close($return, $figures, $payable, $data['filed_on']) : null;

            // [RULE] Filing locks the period.
            $entity = $return->entity_type === VatReturn::GALA ? PeriodLock::ENTITY_GALA : PeriodLock::ENTITY_LANDLORD;
            for ($month = CarbonImmutable::parse($return->from_date->format('Y-m-d'), 'UTC'); $month->format('Y-m') <= $return->to_date->format('Y-m'); $month = $month->addMonth()) {
                if (! $this->locks->isPeriodLocked($month->format('Y-m'), $entity, $return->landlord_id)) {
                    $this->locks->lock($month->format('Y-m'), $by, "VAT return {$return->period} filed (FTA reference {$data['fta_reference']})", $entity, $return->landlord_id);
                }
            }

            $this->attachments->store($acknowledgment, $return, AttachmentType::VatAcknowledgment);

            $payload = $this->builder->payload($figures) + [
                'filing' => ['fta_reference' => $data['fta_reference'], 'filed_on' => $data['filed_on'], 'recorded_by' => $by->name, 'closing_journal' => $closing?->ref],
            ];
            $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $pdf = $this->pdf->renderHtml(view('vat.pdf', ['r' => $payload])->render());

            $folder = 'vat-returns/'.($return->landlord?->code ?? 'gala').'/'.$return->period;
            Storage::disk('local')->put("{$folder}/vat201.json", $json);
            Storage::disk('local')->put("{$folder}/vat201.pdf", $pdf);

            $return->update([
                'status' => VatReturn::FILED, 'filed_by' => $by->id, 'filed_at' => now(), 'filed_on' => $data['filed_on'], 'fta_reference' => $data['fta_reference'],
                'refund_requested' => $figures['refund_requested'], 'payable' => Money::decimal($payable), 'closing_journal_entry_id' => $closing?->id,
                'payload' => $json, 'payload_path' => "{$folder}/vat201.json", 'payload_sha256' => hash('sha256', $json),
                'pdf_path' => "{$folder}/vat201.pdf", 'pdf_sha256' => hash('sha256', $pdf),
            ]);

            // [RULE] Every input VAT claim in this return is stamped with it: it can never move or be claimed again.
            if ($return->entity_type === VatReturn::GALA) {
                app(InputVatClaims::class)->stampFiled($return);
            }

            AuditLog::record('vat_return.filed', $return, meta: ['period' => $return->period, 'entity' => $return->landlord?->code ?? 'gala',
                'fta_reference' => $data['fta_reference'], 'payable' => Money::decimal($payable), 'payload_sha256' => $return->payload_sha256]);

            return $return;
        });
    }

    /** Record the payment to the FTA, made by a person through the bank. Dr VAT Control, Cr Bank. */
    public function recordPayment(VatReturn $return, array $input, ?UploadedFile $proof, User $by): VatReturn
    {
        $this->expect($return, [VatReturn::FILED], 'A payment is recorded against a filed return that has not been paid yet.');

        if (Money::fils($return->payable) <= 0) {
            throw ValidationException::withMessages(['amount' => 'This return has no tax to pay: Box 14 is '.Money::format($return->payable).'.']);
        }

        $data = Validator::make($input + ['proof' => $proof], [
            'payment_reference' => ['required', 'string', 'max:100'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$return->filed_on->format('Y-m-d'), 'before_or_equal:'.Dubai::today()->toDateString()],
            'amount' => ['required', 'regex:/^\d{1,11}(\.\d{1,2})?$/'],
            'proof' => ['nullable', 'file', 'max:'.AttachmentService::MAX_KILOBYTES],
        ], ['payment_reference.required' => 'Enter the bank or FTA payment reference.'])->validate();

        $amount = Money::fils($data['amount']);
        if ($amount !== Money::fils($return->payable)) {
            throw ValidationException::withMessages(['amount' => 'The payment is the payable tax of this return: '.Money::format($return->payable).'.']);
        }

        return DB::transaction(function () use ($return, $data, $amount, $proof, $by, $input) {
            $entry = null;

            if ($return->entity_type === VatReturn::GALA) {
                $entry = $this->journals->postGala($data['paid_on'], 'S12', "VAT return {$return->period} paid to the FTA, reference {$data['payment_reference']}",
                    [J::dr('2300', $amount), J::cr($input['bank'] ?? Account::BANK_OPERATING, $amount)], ['source_type' => 'vat_return', 'source_id' => $return->id]);
            }
            if ($proof) {
                $this->attachments->store($proof, $return, AttachmentType::VatPaymentProof);
            }

            $return->update(['status' => VatReturn::PAID, 'paid_by' => $by->id, 'paid_at' => now(), 'paid_on' => $data['paid_on'],
                'paid_amount' => Money::decimal($amount), 'payment_reference' => $data['payment_reference'], 'payment_journal_entry_id' => $entry?->id]);

            AuditLog::record('vat_return.paid', $return, meta: ['period' => $return->period, 'amount' => Money::decimal($amount), 'payment_reference' => $data['payment_reference']]);

            return $return;
        });
    }

    /**
     * An entry in the adjustment column. It always has a note and a supporting file, and it posts its
     * VAT to the ledger so the return still ties.
     */
    public function addAdjustment(VatReturn $return, array $input, ?UploadedFile $file, User $by): VatAdjustment
    {
        if ($return->entity_type !== VatReturn::GALA) {
            throw ValidationException::withMessages(['box' => 'Adjustments are entered on Gala Guests\' own return only.']);
        }
        $this->expect($return, [VatReturn::DRAFT, VatReturn::REVIEWED, VatReturn::READY], 'A filed return is not adjusted. Enter the correction on the next return.');

        // [RULE] Only where the VAT201 form itself has an Adjustment column, so every adjustment can be typed in.
        $boxes = VatReturnBuilder::ADJUSTMENT_BOXES;
        $data = Validator::make($input + ['file' => $file], [
            'box' => ['required', Rule::in($boxes)],
            'vat' => ['required', 'regex:/^-?\d{1,11}(\.\d{1,2})?$/', 'not_in:0,0.0,0.00,-0,-0.0,-0.00'],
            'reason_type' => ['required', Rule::in(array_keys(VatAdjustment::REASONS))],
            'correction_route' => ['required', Rule::in(array_keys(VatAdjustment::ROUTES))],
            'relates_to_period' => ['nullable', 'regex:/^\d{4}-Q[1-4]$/'],
            'note' => ['required', 'string', 'min:10', 'max:2000'],
            'contra_account' => ['required', Rule::exists('accounts', 'code')->where('book', Account::GALA)->whereNull('dimension'), Rule::notIn(self::VAT_ACCOUNTS)],
            'file' => ['required', 'file', 'max:'.AttachmentService::MAX_KILOBYTES],
        ], [
            'box.in' => 'Adjustments are entered only where the VAT201 form has an Adjustment column: Boxes 1a to 1g and 9.',
            'note.required' => 'Say what this adjustment is and why. The note is kept with the return.',
            'note.min' => 'Say what this adjustment is and why, in a sentence.',
            'file.required' => 'Attach the document that supports this adjustment.',
            'contra_account.required' => 'Choose the account the other side of the adjustment goes to.',
            'contra_account.not_in' => 'The other side of an adjustment is not a VAT account.',
        ])->validate();

        if ($data['reason_type'] === 'prior_period_error' && ($data['correction_route'] === 'not_a_correction' || empty($data['relates_to_period']))) {
            throw ValidationException::withMessages(['correction_route' => 'A correction of an earlier period names that period and how it is corrected.']);
        }

        return DB::transaction(function () use ($return, $data, $file, $by) {
            $vat = Money::fils($data['vat']);
            $box = $data['box'];
            $context = ['source_type' => 'vat_return', 'source_id' => $return->id];
            $description = "VAT return {$return->period}, adjustment to Box {$box}: ".$data['note'];

            // Output boxes: more VAT due is a credit to output VAT. Input boxes: more VAT recoverable is a debit to input VAT.
            $lines = match (true) {
                in_array($box, VatReturnBuilder::STANDARD_BOXES, true) => [J::cr('2200', $vat, ['tax_code' => $this->codeForBox($box)]), J::dr($data['contra_account'], $vat)],
                in_array($box, ['3', '6', '7'], true) => [J::cr('2210', $vat, ['tax_code' => $box === '3' ? 'RC-OUT' : 'P-IMG']), J::dr($data['contra_account'], $vat)],
                $box === '9' => [J::dr('1300', $vat, ['tax_code' => 'P-SR']), J::cr($data['contra_account'], $vat)],
                default => [J::dr('1310', $vat, ['tax_code' => 'P-RC']), J::cr($data['contra_account'], $vat)],
            };

            $entry = $this->journals->postGala(Dubai::today()->toDateString(), VatReturnBuilder::ADJUSTMENT_STAGE, $description, $lines, $context);

            $adjustment = VatAdjustment::create([
                'vat_return_id' => $return->id, 'box' => $box, 'vat' => Money::decimal($vat), 'reason_type' => $data['reason_type'],
                'correction_route' => $data['correction_route'], 'relates_to_period' => $data['relates_to_period'] ?? null, 'note' => $data['note'],
                'contra_account' => $data['contra_account'], 'journal_entry_id' => $entry->id, 'created_by' => $by->id,
            ]);
            $this->attachments->store($file, $adjustment, AttachmentType::VatAdjustment);

            $this->backToDraft($return);

            return $adjustment;
        });
    }

    /** Take an adjustment off a return that is not filed yet. Its journal is reversed, not deleted. */
    public function removeAdjustment(VatAdjustment $adjustment, ?string $reason, User $by): void
    {
        $return = $adjustment->vatReturn;
        $this->expect($return, [VatReturn::DRAFT, VatReturn::REVIEWED, VatReturn::READY], 'An adjustment on a filed return is not removed. Enter the correction on the next return.');

        $reason = trim((string) $reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['removal_reason' => 'Say why the adjustment is removed.']);
        }
        if ($adjustment->removed_at !== null) {
            return;
        }

        DB::transaction(function () use ($adjustment, $return, $reason, $by) {
            if ($adjustment->journalEntry) {
                $this->journals->reverse($adjustment->journalEntry, Dubai::today()->toDateString(), VatReturnBuilder::ADJUSTMENT_STAGE,
                    "Adjustment to Box {$adjustment->box} of VAT return {$return->period} removed: {$reason}", ['source_type' => 'vat_return', 'source_id' => $return->id]);
            }
            $adjustment->update(['removed_at' => now(), 'removed_by' => $by->id, 'removal_reason' => mb_substr($reason, 0, 255)]);
            $this->backToDraft($return);
        });
    }

    // ---- Internals ----------------------------------------------------------------------------

    /**
     * Close the period's output and input VAT into VAT Control. Excess recoverable tax stays in VAT
     * Control to be carried forward, or goes to VAT Refundable when a refund was requested.
     */
    private function close(VatReturn $return, array $figures, int $payable, string $date)
    {
        $vat = fn (array $boxes) => array_sum(array_map(fn ($b) => Money::fils($figures['boxes'][$b]['vat']) + Money::fils($figures['boxes'][$b]['adjustment']), $boxes));

        $lines = array_values(array_filter([
            J::dr('2200', $vat(VatReturnBuilder::STANDARD_BOXES)),
            J::dr('2210', $vat(['3', '6', '7'])),
            J::cr('1300', $vat(['9'])),
            J::cr('1310', $vat(['10'])),
            J::cr($payable < 0 && $figures['refund_requested'] ? '1320' : '2300', $payable),
        ], fn (array $line) => ($line['debit'] ?? 0) + ($line['credit'] ?? 0) !== 0));

        if ($lines === []) {
            return null; // a nil return moves nothing
        }

        return $this->journals->postGala($date, VatReturnBuilder::CLOSING_STAGE, "VAT return {$return->period} filed: output and input VAT closed to VAT Control",
            $lines, ['source_type' => 'vat_return', 'source_id' => $return->id]);
    }

    private function codeForBox(string $box): string
    {
        foreach (VatReturnBuilder::TAX_CODES as $code => $definition) {
            if ($definition['boxes'] === [$box] && str_starts_with($code, 'SR-')) {
                return $code;
            }
        }

        throw new \LogicException("No tax code for Box {$box}.");
    }

    private function backToDraft(VatReturn $return): void
    {
        if ($return->status !== VatReturn::DRAFT) {
            $this->reopen($return);
        }
    }

    private function expect(VatReturn $return, array $statuses, string $message): void
    {
        if (! in_array($return->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => $message.' This return is '.strtolower($return->statusLabel()).'.']);
        }
    }

    /** Gala Guests files a landlord's return only when appointed to. */
    private function assertGalaMayFile(VatReturn $return): void
    {
        if ($return->entity_type === VatReturn::LANDLORD && ! ($return->landlord->vat_registered && $return->landlord->gala_files_return)) {
            throw ValidationException::withMessages(['status' => 'Gala Guests does not file this landlord\'s return. The landlord files it; send the VAT pack instead.']);
        }
    }
}
