<?php

namespace App\Services\Vat;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\VatBoxConfirmation;
use App\Models\VatReturn;
use App\Models\VatReturnNote;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The accountant's box-by-box confirmation of a VAT return, and the notes kept with it.
 *
 * A confirmation records the box's figures as they stood. If anything later moves the box (a new
 * invoice, a credit note, an adjustment), the confirmation no longer matches and the box must be
 * confirmed again before the return can be signed off or marked ready to file.
 */
class VatAccountantReview
{
    /**
     * Each box of the form with its figures, whether it needs confirming and its confirmation state.
     *
     * @return array<string, array{box: string, label: string, fields: list<string>, amount: string, vat: string, adjustment: string, required: bool, state: string, confirmation: ?VatBoxConfirmation, composition: array<string, int>, guidance: string}>
     */
    public function boxes(VatReturn $return, array $figures): array
    {
        $confirmations = $return->confirmations()->with('confirmedBy')->get()->keyBy('box');
        $rows = [];

        foreach (VatReturnBuilder::FORM_FIELDS as $box => $fields) {
            $b = $figures['boxes'][$box];
            $confirmation = $confirmations->get($box);
            $required = $this->carriesFigure($b);
            $fresh = $confirmation && $this->matches($confirmation, $b);

            $rows[$box] = [
                'box' => (string) $box, 'label' => VatReturnBuilder::BOXES[$box], 'fields' => $fields,
                'amount' => $b['amount'], 'vat' => $b['vat'], 'adjustment' => $b['adjustment'],
                'required' => $required,
                'state' => $fresh ? 'confirmed' : ($confirmation ? 'changed' : ($required ? 'open' : 'nil')),
                'confirmation' => $confirmation,
                'composition' => VatReturnBuilder::composition($figures['items'][$box] ?? []),
                'guidance' => VatReturnBuilder::BOX_GUIDANCE[$box],
            ];
        }

        return $rows;
    }

    /** Boxes that carry a figure and are not confirmed against the current figures. @return list<string> */
    public function outstanding(VatReturn $return, array $figures): array
    {
        return array_values(array_map(fn ($row) => $row['box'], array_filter($this->boxes($return, $figures), fn ($row) => $row['required'] && $row['state'] !== 'confirmed')));
    }

    /**
     * Confirm boxes against the figures as they stand now, each with an optional note.
     *
     * @param  list<string>  $boxes
     * @param  array<string, ?string>  $notes  box => note
     */
    public function confirm(VatReturn $return, array $figures, array $boxes, array $notes, User $by): int
    {
        if ($return->isFiled()) {
            throw ValidationException::withMessages(['confirm' => 'A filed return is not confirmed again. Add a note instead.']);
        }

        $data = Validator::make(['boxes' => $boxes, 'notes' => $notes], [
            'boxes' => ['required', 'array', 'min:1'],
            'boxes.*' => ['string', Rule::in(array_map('strval', array_keys(VatReturnBuilder::FORM_FIELDS)))],
            'notes' => ['array'],
            'notes.*' => ['nullable', 'string', 'max:2000'],
        ], ['boxes.required' => 'Tick the boxes you have checked.', 'boxes.*.in' => 'That is not a box of the VAT201 form.'])->validate();

        return DB::transaction(function () use ($return, $figures, $data, $by) {
            foreach (array_unique($data['boxes']) as $box) {
                $b = $figures['boxes'][$box];
                $note = trim((string) ($data['notes'][$box] ?? ''));

                VatBoxConfirmation::updateOrCreate(['vat_return_id' => $return->id, 'box' => $box], [
                    'amount' => $b['amount'], 'vat' => $b['vat'], 'adjustment' => $b['adjustment'],
                    'note' => $note !== '' ? $note : null, 'confirmed_by' => $by->id, 'confirmed_at' => now(),
                ]);
            }

            AuditLog::record('vat_return.boxes_confirmed', $return, meta: ['period' => $return->period, 'boxes' => array_values(array_unique($data['boxes'])), 'by' => $by->name]);

            return count(array_unique($data['boxes']));
        });
    }

    /** A note on the return, at any stage, filed or not. Notes are kept; they are never edited. */
    public function addNote(VatReturn $return, ?string $box, ?string $body, User $by): VatReturnNote
    {
        $data = Validator::make(['box' => $box, 'body' => $body], [
            'box' => ['nullable', 'string', Rule::in(array_merge(array_map('strval', array_keys(VatReturnBuilder::FORM_FIELDS)), ['12', '13', '14', '15']))],
            'body' => ['required', 'string', 'min:2', 'max:5000'],
        ], ['body.required' => 'Write the note.'])->validate();

        return VatReturnNote::create(['vat_return_id' => $return->id, 'box' => $data['box'] ?: null, 'body' => trim($data['body']), 'user_id' => $by->id]);
    }

    private function carriesFigure(array $b): bool
    {
        return Money::fils($b['amount']) !== 0 || Money::fils($b['vat']) !== 0 || Money::fils($b['adjustment']) !== 0;
    }

    private function matches(VatBoxConfirmation $c, array $b): bool
    {
        return Money::fils($c->amount) === Money::fils($b['amount']) && Money::fils($c->vat) === Money::fils($b['vat']) && Money::fils($c->adjustment) === Money::fils($b['adjustment']);
    }
}
