<?php

namespace App\Console\Commands;

use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\Reservation;
use App\Services\Documents\SerialAllocator;
use App\Services\Ledger\ReservationLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class LedgerPostCommand extends Command
{
    protected $signature = 'ledger:post';

    protected $description = 'Post any journal entries that are missing for reservations with documents (safe to run twice)';

    public function handle(ReservationLedger $ledger, SerialAllocator $serials): int
    {
        $before = JournalEntry::count();
        $failed = 0;

        Reservation::whereIn('id', Document::query()->select('reservation_id'))->orderBy('check_in')->orderBy('id')
            ->each(function (Reservation $reservation) use ($ledger, $serials, &$failed) {
                try {
                    DB::transaction(function () use ($reservation, $ledger, $serials) {
                        $serials->lock();

                        $invoices = Document::where('reservation_id', $reservation->id)->liveInvoices()->get();
                        $guest = $invoices->first(fn (Document $d) => $d->type === DocumentType::TaxInvoiceGuest);
                        $posted = JournalEntry::standing()->posted()->where('reservation_id', $reservation->id)->whereIn('stage', ['S3b', 'S3c', 'S3d'])->exists();

                        if ($guest && ! $posted) {
                            // Invoiced before the ledger existed, or its journals were never written.
                            $ledger->converted($reservation, $guest, $invoices->first(fn (Document $d) => $d->type === DocumentType::TaxInvoiceFee));
                        } elseif (! $guest) {
                            $ledger->sync($reservation);
                        }
                    });
                } catch (Throwable $e) {
                    $failed++;
                    $this->error("Reservation {$reservation->hostaway_reservation_id}: {$e->getMessage()}");
                }
            });

        $this->info((JournalEntry::count() - $before).' journal entries written.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
