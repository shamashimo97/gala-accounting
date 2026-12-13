<?php

namespace App\Http\Controllers;

use App\Enums\ReservationStatus;
use App\Exceptions\HostawayException;
use App\Models\BankLineMatch;
use App\Models\Channel;
use App\Models\Document;
use App\Models\ExpectedMovement;
use App\Models\JournalEntry;
use App\Models\Reservation;
use App\Models\ReservationSnapshot;
use App\Services\Documents\InvoiceReadiness;
use App\Services\Hostaway\HostawaySync;
use App\Services\Hostaway\ReservationImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ReservationController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string'],
            'channel' => ['nullable', 'integer'],
            'breakdown' => ['nullable', 'string'],
            'mapping' => ['nullable', 'in:mapped,unmapped'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $query = Reservation::with(['listing.property.landlord', 'channel'])
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q
                ->where('guest_name', 'like', "%{$term}%")
                ->orWhere('channel_confirmation_code', 'like', "%{$term}%")
                ->orWhere('hostaway_reservation_id', $term)))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['channel'] ?? null, fn ($q, $v) => $q->where('channel_id', $v))
            ->when($filters['breakdown'] ?? null, fn ($q, $v) => $q->where('breakdown_status', $v))
            ->when(($filters['mapping'] ?? null) === 'mapped', fn ($q) => $q->whereHas('listing', fn ($q) => $q->whereNotNull('property_id')))
            ->when(($filters['mapping'] ?? null) === 'unmapped', fn ($q) => $q->whereHas('listing', fn ($q) => $q->whereNull('property_id')))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('check_in', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('check_in', '<=', $v));

        return view('reservations.index', [
            'reservations' => $query->orderByDesc('check_in')->orderByDesc('id')->paginate(50)->withQueryString(),
            'filters' => $filters,
            'statuses' => ReservationStatus::cases(),
            'channels' => Channel::orderBy('sort')->get(),
            'totals' => [
                'all' => Reservation::count(),
                'flagged' => Reservation::where('breakdown_status', Reservation::BREAKDOWN_FLAGGED)->count(),
            ],
        ]);
    }

    public function show(Reservation $reservation, InvoiceReadiness $readiness): View
    {
        $reservation->load(['listing.property.landlord', 'channel', 'lines', 'snapshots.syncRun', 'discrepancies']);

        return view('reservations.show', [
            'reservation' => $reservation,
            'subtotals' => ReservationImporter::subtotals($reservation),
            'documents' => Document::where('reservation_id', $reservation->id)->withCount('creditNotes')->orderBy('id')->get(),
            'assessment' => $readiness->assess($reservation),
            'journal' => JournalEntry::where('reservation_id', $reservation->id)->with(['lines.account', 'reversal'])->orderBy('id')->get(),
            'bankMovement' => ExpectedMovement::where('source', 'channel_payout')->where('reservation_id', $reservation->id)->with(['matches.line.account', 'matches.line.cycle', 'matches.line.import'])->first(),
            'bankVariances' => BankLineMatch::whereNull('reversed_at')->where('kind', 'variance')
                ->whereHas('expected', fn ($q) => $q->where('reservation_id', $reservation->id))->with('journalEntry')->get(),
        ]);
    }

    /** The raw Hostaway JSON. It carries guest contact details, so it is limited to accountants and super admins. */
    public function snapshot(Reservation $reservation, ReservationSnapshot $snapshot): JsonResponse
    {
        abort_unless($snapshot->reservation_id === $reservation->id, 404);

        return response()->json($snapshot->data(), 200, ['X-Snapshot-Sha256' => $snapshot->sha256], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function sync(Request $request, Reservation $reservation, HostawaySync $sync): RedirectResponse
    {
        try {
            $run = $sync->reservation($reservation->hostaway_reservation_id, 'ui', $request->user()->id);
        } catch (HostawayException $e) {
            return back()->withErrors(['sync' => $e->getMessage()]);
        }

        return back()->with('status', match (true) {
            ($run->counts['not_found'] ?? 0) > 0 => 'Hostaway no longer returns this reservation.',
            ($run->counts['updated'] ?? 0) > 0 => 'Reservation changed in Hostaway: new snapshot stored.',
            default => 'No change in Hostaway.',
        });
    }
}
