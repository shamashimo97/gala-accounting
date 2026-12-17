<?php

namespace App\Http\Controllers;

use App\Enums\DocumentType;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Landlord;
use App\Models\VatAdjustment;
use App\Models\VatReturn;
use App\Services\Vat\FafGenerator;
use App\Services\Vat\FafValidator;
use App\Services\Vat\LandlordVatPack;
use App\Services\Vat\VatAccountantReview;
use App\Services\Vat\VatFilingService;
use App\Services\Vat\VatMonitor;
use App\Services\Vat\VatReturnBuilder;
use App\Support\Dubai;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class VatController extends Controller
{
    public function __construct(private VatReturnBuilder $vat, private VatFilingService $filing) {}

    public function index(VatMonitor $monitor): View
    {
        $current = $this->vat->periodFor();
        $landlords = Landlord::where('vat_registered', true)->orderBy('code')->get();

        return view('vat.index', [
            'current' => $current,
            'previous' => $this->vat->periodFor($this->vat->period($current)['from']->subDay()),
            'deadlines' => $monitor->deadlines(),
            'returns' => VatReturn::with('landlord')->whereIn('status', [VatReturn::FILED, VatReturn::PAID])->orderByDesc('to_date')->limit(20)->get(),
            'landlords' => $landlords->map(fn (Landlord $l) => ['landlord' => $l, 'period' => $this->vat->periodFor(null, $l)]),
            'thresholds' => $monitor->thresholds(),
            'allLandlords' => $landlords,
            'quarter' => $this->vat->period($this->vat->periodFor($this->vat->period($current)['from']->subDay())),
        ]);
    }

    // ---- Gala Guests' own return ---------------------------------------------------------------

    public function gala(string $period): View
    {
        $return = $this->vat->build($period);

        return $this->page($return, null);
    }

    public function box(string $period, string $box): View
    {
        return $this->boxPage($this->vat->build($period), $box, null);
    }

    public function export(Request $request, string $period): Response
    {
        return $this->exportReturn($request, $this->vat->build($period), "vat201-{$period}");
    }

    /** The guided screen for typing the return into EmaraTax: each box with a copy button, in the portal's order. */
    public function assistant(string $period): View
    {
        $record = $this->filing->record($period);

        return view('vat.file', ['r' => $this->filing->figures($record), 'record' => $record, 'landlord' => null]);
    }

    // ---- A VAT-registered landlord's return ----------------------------------------------------

    public function landlord(Landlord $landlord, string $period): View
    {
        return $this->page($this->vat->buildForLandlord($landlord, $period), $landlord);
    }

    public function landlordBox(Landlord $landlord, string $period, string $box): View
    {
        return $this->boxPage($this->vat->buildForLandlord($landlord, $period), $box, $landlord);
    }

    public function landlordExport(Request $request, Landlord $landlord, string $period): Response
    {
        return $this->exportReturn($request, $this->vat->buildForLandlord($landlord, $period), "vat201-{$landlord->code}-{$period}");
    }

    public function landlordAssistant(Landlord $landlord, string $period): View
    {
        abort_unless($landlord->vat_registered && $landlord->gala_files_return, 404);
        $record = $this->filing->record($period, $landlord);

        return view('vat.file', ['r' => $this->filing->figures($record), 'record' => $record, 'landlord' => $landlord]);
    }

    public function landlordPack(Landlord $landlord, string $period, LandlordVatPack $packs): BinaryFileResponse
    {
        $pack = $packs->build($landlord, $period);
        AuditLog::record('landlord_vat_pack.downloaded', $landlord, meta: ['period' => $period, 'files' => count($pack['files'])]);

        return response()->download(Storage::disk('local')->path($pack['path']), $pack['name'], ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    public function sendLandlordPack(Request $request, Landlord $landlord, string $period, LandlordVatPack $packs): RedirectResponse
    {
        $data = $request->validate(['to' => ['nullable', 'email', 'max:255']]);
        $to = $packs->send($landlord, $period, $data['to'] ?? null);

        return back()->with('status', "The VAT pack for {$period} was sent to {$to}.");
    }

    // ---- The filing workflow -------------------------------------------------------------------

    public function advance(Request $request, VatReturn $return, string $action): RedirectResponse
    {
        $user = $request->user();

        $message = match ($action) {
            'review' => [$this->signOff($request, $return), 'Signed off by '.$user->name.'. The return is reviewed.'][1],
            'ready' => [$this->filing->markReady($return, $user), 'Ready to file. Nothing is sent to the FTA from here: file it on EmaraTax, then record the filing.'][1],
            'reopen' => [$this->filing->reopen($return), 'Back in draft.'][1],
            'filed' => [$this->filing->recordFiling($return, $request->only(['fta_reference', 'filed_on', 'refund_requested']), $request->file('acknowledgment'), $user),
                "Recorded as filed. The months of {$return->period} are now locked."][1],
            'paid' => [$this->filing->recordPayment($return, $request->only(['payment_reference', 'paid_on', 'amount']), $request->file('proof'), $user), 'Payment recorded.'][1],
            default => abort(404),
        };

        return redirect($this->returnUrl($return))->with('status', $message);
    }

    /** The accountant ticks the boxes checked, each with an optional note. */
    public function confirmBoxes(Request $request, VatReturn $return, VatAccountantReview $review): RedirectResponse
    {
        $count = $review->confirm($return, $this->filing->figures($return), (array) $request->input('boxes', []), (array) $request->input('box_notes', []), $request->user());

        return redirect($this->returnUrl($return).'#accountant-review')->with('status', $count === 1 ? 'Box confirmed.' : "{$count} boxes confirmed.");
    }

    public function storeNote(Request $request, VatReturn $return, VatAccountantReview $review): RedirectResponse
    {
        $review->addNote($return, $request->input('box'), $request->input('body'), $request->user());

        return redirect($this->returnUrl($return).'#accountant-notes')->with('status', 'Note added.');
    }

    private function signOff(Request $request, VatReturn $return): VatReturn
    {
        $request->validate(['declaration' => ['accepted']], ['declaration.accepted' => 'Tick the declaration to sign off.']);

        return $this->filing->markReviewed($return, $request->user(), $request->input('review_note'));
    }

    public function storeAdjustment(Request $request, VatReturn $return): RedirectResponse
    {
        $this->filing->addAdjustment($return, $request->only(['box', 'vat', 'reason_type', 'correction_route', 'relates_to_period', 'note', 'contra_account']), $request->file('file'), $request->user());

        return redirect($this->returnUrl($return))->with('status', 'Adjustment added and posted to the ledger. The return is back in draft.');
    }

    public function destroyAdjustment(Request $request, VatAdjustment $adjustment): RedirectResponse
    {
        $this->filing->removeAdjustment($adjustment, $request->input('removal_reason'), $request->user());

        return redirect($this->returnUrl($adjustment->vatReturn))->with('status', 'Adjustment removed and its journal reversed.');
    }

    /** What was filed, exactly as it was filed. */
    public function download(VatReturn $return, string $kind): Response
    {
        abort_unless($return->isFiled(), 404);

        if ($kind === 'acknowledgment') {
            $attachment = $return->attachments()->where('type', 'vat_acknowledgment')->latest('id')->firstOrFail();

            return Storage::disk($attachment->disk)->download($attachment->path, $attachment->original_name);
        }

        $path = match ($kind) {
            'json' => $return->payload_path,
            'pdf' => $return->pdf_path,
            default => abort(404),
        };
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, 'vat201-'.($return->landlord?->code ?? 'gala')."-{$return->period}.{$kind}");
    }

    // ---- FTA Audit File ------------------------------------------------------------------------

    public function faf(Request $request, FafGenerator $generator, FafValidator $validator): Response
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'landlord_id' => ['nullable', 'integer', Rule::exists('landlords', 'id')],
        ]);

        $landlord = isset($data['landlord_id']) ? Landlord::findOrFail($data['landlord_id']) : null;
        $file = $generator->generate($data['from'], $data['to'], $landlord);
        $check = $validator->validate($file['content']);

        // A file that does not validate is not handed out: the problems are shown instead.
        if (! $check['ok']) {
            throw ValidationException::withMessages(['faf' => array_slice($check['problems'], 0, 12)]);
        }

        AuditLog::record('faf.generated', $landlord, meta: ['from' => $data['from'], 'to' => $data['to'], 'entity' => $landlord?->code ?? 'gala',
            'sha256' => hash('sha256', $file['content']), 'lines' => $check['tables']]);

        return response($file['content'], 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$file['name']}\""]);
    }

    // ---- Shared ----------------------------------------------------------------------------------

    private function page(array $return, ?Landlord $landlord): View
    {
        $record = $this->filing->record($return['period'], $landlord);
        $from = CarbonImmutable::parse($return['from'], 'UTC');
        $to = CarbonImmutable::parse($return['to'], 'UTC');

        $figures = ['refund_requested' => $record->refund_requested] + $return;

        return view('vat.return', [
            'r' => $figures,
            'review' => app(VatAccountantReview::class)->boxes($record, $figures),
            'notes' => $record->notes()->with('user')->get(),
            'proFormas' => $this->openProFormas($return, $landlord),
            'questionsUrl' => $this->accountantQuestionsUrl(),
            'record' => $record->load(['adjustments.attachments', 'adjustments.journalEntry', 'adjustments.createdBy', 'reviewedBy', 'readyBy', 'filedBy', 'paidBy', 'closingEntry', 'paymentEntry']),
            'landlord' => $landlord,
            'previous' => $this->vat->periodFor($from->subDay(), $landlord),
            'next' => $this->vat->periodFor($to->addDay(), $landlord),
            'current' => $this->vat->periodFor(null, $landlord),
            'ended' => Dubai::today()->toDateString() > $return['to'],
            'changedSinceFiling' => $record->isFiled() && $this->filedFiguresDiffer($record, $return),
            'changedSinceReady' => $record->status === VatReturn::READY && $record->figures_hash !== $this->vat->figuresHash(['refund_requested' => $record->refund_requested] + $return),
            'canFile' => $landlord === null || ($landlord->vat_registered && $landlord->gala_files_return),
            'contraAccounts' => $landlord ? collect() : Account::where('book', Account::GALA)->whereNull('dimension')
                ->whereNotIn('code', ['2200', '2210', '1300', '1310', '1320', '2300'])->orderBy('code')->get(),
        ]);
    }

    /**
     * Pro formas are not tax documents and are never on a return. Those still open for supplies in
     * the period are shown so the accountant knows what will reach a return once invoiced.
     *
     * @return array{count: int, net: string, vat: string, url: string}
     */
    private function openProFormas(array $return, ?Landlord $landlord): array
    {
        $query = Document::currentProForma()->where('type', $landlord ? DocumentType::ProFormaGuest : DocumentType::ProFormaFee)
            ->whereBetween('date_of_supply', [$return['from'], $return['to']])
            ->when($landlord, fn ($q) => $q->where('landlord_id', $landlord->id));

        return [
            'count' => (clone $query)->count(),
            'net' => (string) (clone $query)->sum('net'),
            'vat' => (string) (clone $query)->sum('vat'),
            'url' => route('documents.index', array_filter(['kind' => 'pro_formas', 'side' => $landlord ? 'guest' : 'fee', 'landlord_id' => $landlord?->id])),
        ];
    }

    /** The accountant's questionnaire on open tax treatments, where the app has one. */
    private function accountantQuestionsUrl(): ?string
    {
        return Route::has('accountant-questions.index') ? route('accountant-questions.index') : null;
    }

    private function boxPage(array $return, string $box, ?Landlord $landlord): View
    {
        abort_unless(isset($return['items'][$box]) || $box === 'not-reported', 404);

        return view('vat.box', [
            'r' => $return,
            'box' => $box,
            'landlord' => $landlord,
            'label' => $box === 'not-reported' ? 'Not reported on the return' : VatReturnBuilder::BOXES[$box],
            'items' => $box === 'not-reported' ? $return['not_reported'] : $return['items'][$box],
        ]);
    }

    private function exportReturn(Request $request, array $return, string $name): Response
    {
        if ($request->query('format') === 'json') {
            return response()->json($this->vat->payload($return), 200, ['Content-Disposition' => "attachment; filename=\"{$name}.json\""], JSON_PRETTY_PRINT);
        }
        if ($request->query('format') === 'lines') {
            return response($this->vat->linesCsv($return), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$name}-lines.csv\""]);
        }

        return response($this->vat->csv($return), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$name}.csv\""]);
    }

    private function filedFiguresDiffer(VatReturn $record, array $live): bool
    {
        $filed = json_decode((string) $record->payload, true);

        return ! is_array($filed) || $filed['boxes'] != $live['boxes'] || $filed['totals'] != $live['totals'];
    }

    private function returnUrl(VatReturn $return): string
    {
        return $return->landlord_id ? route('vat.landlord', [$return->landlord_id, $return->period]) : route('vat.gala', $return->period);
    }
}
