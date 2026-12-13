<?php

namespace App\Services\Reconciliation;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankCycle;
use App\Models\CompanyExpense;
use App\Models\Discrepancy;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\Payout;
use App\Models\ReconciliationRun;
use App\Models\Statement;
use App\Models\StatementImport;
use App\Models\VatReturn;
use App\Services\Bank\BankReports;
use App\Services\Ledger\LedgerReports;
use App\Services\Statements\StatementService;
use App\Services\Vat\VatReturnBuilder;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use ZipArchive;

/**
 * The audit pack: everything an auditor or the FTA asks for, for a date range, for one landlord
 * or for all of them, in one ZIP.
 *
 * Issued PDFs, payout proofs and expense attachments go in exactly as stored. Registers, journals,
 * trial balances, VAT summaries, statements and the reconciliation report are written as CSV.
 * A manifest lists every file with its SHA-256.
 */
class AuditPackBuilder
{
    /** @var array<string, array{bytes: int, sha256: string}> */
    private array $manifest = [];

    private array $missing = [];

    public function __construct(private LedgerReports $reports, private StatementService $statements, private VatReturnBuilder $vat, private BankReports $bank) {}

    /**
     * @return array{path: string, name: string, files: int, missing: list<string>} path is on the local disk
     */
    public function build(string $from, string $to, ?Landlord $landlord = null): array
    {
        foreach ([$from, $to] as $date) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || CarbonImmutable::createFromFormat('!Y-m-d', $date)->format('Y-m-d') !== $date) {
                throw ValidationException::withMessages(['from' => 'Dates must be given as YYYY-MM-DD.']);
            }
        }
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => 'The start date is after the end date.']);
        }

        $this->manifest = [];
        $this->missing = [];

        $name = sprintf('audit-pack_%s_%s_to_%s_%s.zip', $landlord?->code ?? 'all', $from, $to, Dubai::now()->format('Ymd-His'));
        Storage::disk('local')->makeDirectory('audit-packs');
        $path = 'audit-packs/'.$name;

        $zip = new ZipArchive;
        if ($zip->open(Storage::disk('local')->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The audit pack file could not be created.');
        }

        $landlords = $landlord ? collect([$landlord]) : Landlord::orderBy('code')->get();

        $this->documents($zip, $from, $to, $landlord);
        $this->journals($zip, $from, $to, $landlord, $landlords);
        $this->trialBalances($zip, $to, $landlord, $landlords);
        $this->statementFiles($zip, $from, $to, $landlords);
        $this->payoutProofs($zip, $from, $to, $landlord);

        // Gala Guests' own VAT and expenses belong in the full pack, not in one landlord's.
        if ($landlord === null) {
            $this->vatSummaries($zip, $from, $to);
            $this->expenses($zip, $from, $to);
            $this->bank($zip, $from, $to);
        }

        $this->reconciliation($zip, $from, $to, $landlord);

        $this->add($zip, 'README.txt', $this->readme($from, $to, $landlord));

        $rows = [['File', 'Bytes', 'SHA-256']];
        foreach ($this->manifest as $file => $info) {
            $rows[] = [$file, $info['bytes'], $info['sha256']];
        }
        $zip->addFromString('manifest.csv', $this->csv($rows));
        $zip->close();

        return ['path' => $path, 'name' => $name, 'files' => count($this->manifest) + 1, 'missing' => $this->missing];
    }

    // ---- Sections -----------------------------------------------------------------------------

    /** Every tax invoice and credit note PDF, and the serial register of each series. */
    private function documents(ZipArchive $zip, string $from, string $to, ?Landlord $landlord): void
    {
        $documents = Document::tax()->whereBetween('issue_date', [$from, $to.' 23:59:59'])->when($landlord, fn ($q) => $q->where('landlord_id', $landlord->id))
            ->with(['landlord', 'reservation', 'creditedDocument'])->orderBy('series')->orderBy('number')->get();

        $header = ['Serial', 'Master register no.', 'Type', 'Issue date', 'Date of supply', 'Landlord', 'Reservation', 'Net', 'VAT', 'Gross', 'Credits', 'Content hash', 'Chain hash', 'PDF SHA-256', 'PDF file'];
        $registers = [];
        $master = [];

        foreach ($documents as $document) {
            $file = "documents/{$document->series}/{$document->serial}.pdf";

            if (Storage::disk('documents')->exists($document->pdf_path)) {
                $this->add($zip, $file, Storage::disk('documents')->get($document->pdf_path));
            } else {
                $this->missing[] = "{$document->serial}: PDF file is missing";
                $file = 'MISSING';
            }

            $row = [$document->serial, $document->master_serial, $document->type->value, $document->issue_date->format('Y-m-d'), $document->date_of_supply?->format('Y-m-d'),
                $document->landlord?->code, $document->reservation?->hostaway_reservation_id, $document->net, $document->vat, $document->gross,
                $document->creditedDocument?->serial, $document->content_hash, $document->chain_hash, $document->pdf_hash, $file];

            $registers[$document->series][] = $row;
            if ($document->master_serial) {
                $master[$document->master_serial] = $row;
            }
        }

        foreach ($registers as $series => $rows) {
            $this->add($zip, "registers/{$series}.csv", $this->csv([$header, ...$rows]));
        }

        ksort($master);
        $this->add($zip, 'registers/gala-master-register.csv', $this->csv([$header, ...array_values($master)]));
    }

    /** Every journal in the range, line by line, for Gala Guests and for each landlord. */
    private function journals(ZipArchive $zip, string $from, string $to, ?Landlord $landlord, $landlords): void
    {
        $header = ['Ref', 'Date', 'Kind', 'Stage', 'Description', 'Pair', 'Reverses', 'Reservation', 'Document', 'Account', 'Account name', 'Debit', 'Credit', 'Tax code', 'Landlord', 'Channel', 'Source'];

        $rows = function ($query) use ($from, $to) {
            $out = [];
            $entries = $query->whereBetween('entry_date', [$from, $to.' 23:59:59'])->with(['lines.account', 'lines.landlord', 'lines.channel', 'reservation', 'document', 'reverses'])->orderBy('entry_date')->orderBy('id')->get();

            foreach ($entries as $entry) {
                $base = [$entry->ref, $entry->entry_date->format('Y-m-d'), $entry->kind, $entry->stage, $entry->description, $entry->pair_id, $entry->reverses?->ref,
                    $entry->reservation?->hostaway_reservation_id, $entry->document?->serial];

                if ($entry->lines->isEmpty()) {
                    $out[] = [...$base, '', '', $entry->amount, '', '', '', '', $entry->source];
                }
                foreach ($entry->lines as $line) {
                    $out[] = [...$base, $line->account->code, $line->account->name, $line->debit, $line->credit, $line->tax_code, $line->landlord?->code, $line->channel?->name, $entry->source];
                }
            }

            return $out;
        };

        // A landlord's pack carries only the Gala entries that touch that landlord (the paired ones).
        $gala = JournalEntry::where('book', Account::GALA)->when($landlord, fn ($q) => $q->whereHas('lines', fn ($l) => $l->where('landlord_id', $landlord->id)));
        $this->add($zip, 'journals/gala-guests.csv', $this->csv([$header, ...$rows($gala)]));

        foreach ($landlords as $each) {
            $this->add($zip, "journals/{$each->code}.csv", $this->csv([$header, ...$rows(JournalEntry::where('book', Account::LANDLORD)->where('landlord_id', $each->id))]));
        }
    }

    private function trialBalances(ZipArchive $zip, string $to, ?Landlord $landlord, $landlords): void
    {
        $sheet = function (array $tb) use ($to) {
            $rows = [['Account', 'Name', 'Debit', 'Credit', 'As of '.$to]];
            foreach ($tb['rows'] as $row) {
                if ($row['active']) {
                    $rows[] = [$row['account']->code, $row['account']->name, Money::decimal($row['debit']), Money::decimal($row['credit']), ''];
                }
            }
            $rows[] = ['', 'Total', $tb['debit'], $tb['credit'], $tb['balanced'] ? 'Balanced' : 'DOES NOT BALANCE'];

            return $this->csv($rows);
        };

        if ($landlord === null) {
            $this->add($zip, 'trial-balance/gala-guests.csv', $sheet($this->reports->trialBalance(Account::GALA, null, $to)));
        }
        foreach ($landlords as $each) {
            $this->add($zip, "trial-balance/{$each->code}.csv", $sheet($this->reports->trialBalance(Account::LANDLORD, $each->id, $to)));
        }
    }

    /** One line per landlord-month from the ledger, plus the PDF of every statement that was finalised. */
    private function statementFiles(ZipArchive $zip, string $from, string $to, $landlords): void
    {
        $rows = [['Landlord', 'Month', 'Opening', 'Owner share', 'Adjustments', 'Paid out', 'Closing', 'Statement', 'Status', 'Ties to ledger', 'PDF file']];
        $stored = Statement::whereIn('landlord_id', $landlords->pluck('id'))->get()->keyBy(fn (Statement $s) => $s->landlord_id.':'.$s->period);

        foreach ($landlords as $landlord) {
            for ($month = CarbonImmutable::parse(substr($from, 0, 7).'-01', 'UTC'); $month->format('Y-m') <= substr($to, 0, 7); $month = $month->addMonth()) {
                $period = $month->format('Y-m');
                $statement = $stored->get($landlord->id.':'.$period);
                $file = '';

                if ($statement && $statement->pdf_path && $statement->status !== Statement::DRAFT) {
                    if (Storage::disk('documents')->exists($statement->pdf_path)) {
                        $file = "statements/{$statement->number}.pdf";
                        $this->add($zip, $file, Storage::disk('documents')->get($statement->pdf_path));
                    } else {
                        $this->missing[] = "{$statement->number}: PDF file is missing";
                        $file = 'MISSING';
                    }
                }

                try {
                    $s = $this->statements->build($landlord, $period);
                    $rows[] = [$landlord->code, $period, $s['opening'], $s['totals']['owner_share'], $s['adjustments_total'], $s['paid_out'], $s['closing'],
                        $statement?->number, $statement?->status ?? 'not opened', 'yes', $file];
                } catch (LogicException $e) {
                    $rows[] = [$landlord->code, $period, '', '', '', '', '', $statement?->number, $statement?->status ?? 'not opened', 'NO: '.$e->getMessage(), $file];
                }
            }
        }

        $this->add($zip, 'statements/statements.csv', $this->csv($rows));
    }

    private function payoutProofs(ZipArchive $zip, string $from, string $to, ?Landlord $landlord): void
    {
        $rows = [['Ref', 'Paid on', 'Landlord', 'Amount', 'Bank reference', 'Status', 'Override reason', 'Reversal reason', 'Proof file', 'Proof SHA-256']];
        $payouts = Payout::whereBetween('paid_on', [$from, $to.' 23:59:59'])->when($landlord, fn ($q) => $q->where('landlord_id', $landlord->id))->with(['landlord', 'attachments'])->orderBy('paid_on')->orderBy('id')->get();

        foreach ($payouts as $payout) {
            $files = $this->attachments($zip, $payout->attachments, 'payout-proofs', $payout->ref);
            $rows[] = [$payout->ref, $payout->paid_on->format('Y-m-d'), $payout->landlord->code, $payout->amount, $payout->bank_reference, $payout->status,
                $payout->override_reason, $payout->reversal_reason, implode(' | ', array_column($files, 0)), implode(' | ', array_column($files, 1))];
        }

        $this->add($zip, 'payout-proofs/payouts.csv', $this->csv($rows));
    }

    private function vatSummaries(ZipArchive $zip, string $from, string $to): void
    {
        $period = $this->vat->periodFor($from);

        while (true) {
            $return = $this->vat->build($period);
            $this->add($zip, "vat/vat201-{$period}.csv", $this->vat->csv($return));

            $lines = [['Box', 'Date', 'Reference', 'Counterparty', 'Description', 'Tax code', 'Amount', 'VAT']];
            foreach ($return['items'] as $box => $items) {
                foreach ($items as $item) {
                    $lines[] = [$box, $item['date'], $item['ref'], $item['party'], $item['description'], $item['tax_code'], $item['amount'], $item['vat']];
                }
            }
            $this->add($zip, "vat/vat201-{$period}-lines.csv", $this->csv($lines));

            $ties = [['Check', 'Return', 'Ledger', 'Result', 'Problems']];
            foreach ($return['tie_out'] as $tie) {
                $ties[] = [$tie['label'], $tie['return'], $tie['ledger'], $tie['ok'] ? 'OK' : 'FAILS', implode(' | ', $tie['problems'])];
            }
            $this->add($zip, "vat/vat201-{$period}-tie-out.csv", $this->csv($ties));

            if ($return['to'] >= $to) {
                break;
            }
            $period = $this->vat->periodFor(CarbonImmutable::parse($return['to'], 'UTC')->addDay());
        }

        // What was actually filed in the range, exactly as filed.
        foreach (VatReturn::whereIn('status', [VatReturn::FILED, VatReturn::PAID])->where('entity_type', VatReturn::GALA)->where('to_date', '>=', $from)->where('from_date', '<=', $to)->get() as $filed) {
            foreach (['json' => $filed->payload_path, 'pdf' => $filed->pdf_path] as $extension => $path) {
                if ($path && Storage::disk('local')->exists($path)) {
                    $this->add($zip, "vat/filed/vat201-{$filed->period}.{$extension}", Storage::disk('local')->get($path));
                } else {
                    $this->missing[] = "VAT return {$filed->period}: the filed {$extension} is missing";
                }
            }
            foreach ($filed->attachments as $attachment) {
                if (Storage::disk($attachment->disk)->exists($attachment->path)) {
                    $this->add($zip, "vat/filed/{$filed->period}_{$attachment->type->value}_".preg_replace('/[^A-Za-z0-9._-]+/', '_', $attachment->original_name), Storage::disk($attachment->disk)->get($attachment->path));
                }
            }
        }
    }

    private function expenses(ZipArchive $zip, string $from, string $to): void
    {
        $rows = [['Ref', 'Posted on', 'Supplier', 'Supplier TRN', 'Invoice no.', 'Invoice date', 'Status', 'Line', 'Category', 'VAT treatment', 'Tax code', 'Net', 'VAT', 'Paid on', 'Payment reference', 'Attachment', 'Attachment SHA-256']];
        $expenses = CompanyExpense::whereIn('status', [CompanyExpense::POSTED, CompanyExpense::REVERSED])->whereBetween('posted_on', [$from, $to.' 23:59:59'])
            ->with(['supplier', 'lines.account', 'attachments'])->orderBy('posted_on')->orderBy('id')->get();

        foreach ($expenses as $expense) {
            $files = $this->attachments($zip, $expense->attachments, 'expense-attachments', $expense->ref);

            foreach ($expense->lines as $line) {
                $rows[] = [$expense->ref, $expense->posted_on->format('Y-m-d'), $expense->supplier->name, $expense->supplier->trn, $expense->supplier_invoice_no,
                    $expense->invoice_date?->format('Y-m-d'), $expense->status, $line->description, $line->account->name, $line->vat_treatment->label(), $line->tax_code,
                    $line->net, $line->vat, $expense->paid_on?->format('Y-m-d'), $expense->payment_reference, implode(' | ', array_column($files, 0)), implode(' | ', array_column($files, 1))];
            }
        }

        $this->add($zip, 'expense-attachments/expenses.csv', $this->csv($rows));
    }

    /**
     * The bank: for every account the reconciliation statement of the range (PDF and workbook), the cycles
     * with who locked them, the statement files exactly as uploaded, and the reports that tie income to the bank.
     */
    private function bank(ZipArchive $zip, string $from, string $to): void
    {
        $accounts = BankAccount::orderBy('id')->get();
        if ($accounts->isEmpty()) {
            return;
        }

        foreach ($accounts as $account) {
            $name = 'bank/reconciliation/'.str($account->name)->slug()."_{$from}_to_{$to}";
            $this->add($zip, $name.'.pdf', $this->bank->reconciliationPdf($account, $from, $to));
            $this->add($zip, $name.'.xlsx', $this->bank->reconciliationXlsx($account, $from, $to));
        }

        $rows = [['Account', 'IBAN (masked)', 'Cycle', 'From', 'To', 'Status', 'Statement opening', 'Statement closing', 'Uploaded', 'Locked', 'Locked by', 'Last unlocked', 'Unlock reason']];
        $cycles = BankCycle::whereDate('to_date', '>=', $from)->whereDate('from_date', '<=', $to)->with(['account', 'lockedBy'])->orderBy('bank_account_id')->orderBy('from_date')->get();
        foreach ($cycles as $c) {
            $rows[] = [$c->account->name, $c->account->maskedIban(), $c->label(), $c->from_date->format('Y-m-d'), $c->to_date->format('Y-m-d'), $c->statusLabel(), $c->statement_opening, $c->statement_closing,
                $c->uploaded_at ? Dubai::format($c->uploaded_at, 'Y-m-d H:i') : '', $c->locked_at ? Dubai::format($c->locked_at, 'Y-m-d H:i') : '', $c->lockedBy?->name,
                $c->unlocked_at ? Dubai::format($c->unlocked_at, 'Y-m-d H:i') : '', $c->unlock_reason];
        }
        $this->add($zip, 'bank/cycles.csv', $this->csv($rows));

        $rows = [['File in this pack', 'Original name', 'Account', 'Covers from', 'Covers to', 'Lines', 'Read as', 'Uploaded (Dubai)', 'Uploaded by', 'Committed (Dubai)', 'SHA-256']];
        $imports = StatementImport::where('kind', StatementImport::BANK)->whereNotNull('bank_account_id')->where('status', 'committed')
            ->whereDate('to_date', '>=', $from)->whereDate('from_date', '<=', $to)->with(['bankAccount', 'importedBy'])->orderBy('id')->get();
        foreach ($imports as $import) {
            $file = sprintf('bank/statements/%05d_%s', $import->id, preg_replace('/[^A-Za-z0-9._-]+/', '_', $import->original_name));
            if (Storage::disk('local')->exists($import->path)) {
                $this->add($zip, $file, Storage::disk('local')->get($import->path));
            } else {
                $this->missing[] = "Bank statement {$import->original_name} (upload {$import->id})";
                $file = 'MISSING';
            }
            $rows[] = [$file, $import->original_name, $import->bankAccount?->name, $import->from_date?->format('Y-m-d'), $import->to_date?->format('Y-m-d'), $import->rows, $import->parser,
                Dubai::format($import->created_at, 'Y-m-d H:i'), $import->importedBy?->name, $import->confirmed_at ? Dubai::format($import->confirmed_at, 'Y-m-d H:i') : '', $import->sha256];
        }
        $this->add($zip, 'bank/statements/statements.csv', $this->csv($rows));

        foreach (array_keys(BankReports::REPORTS) as $report) {
            $this->add($zip, "bank/{$report}.csv", $this->csv($this->bank->rows($report, $from, $to)));
        }
    }

    /** Every discrepancy raised in the range or still open, and the result of the latest run. */
    private function reconciliation(ZipArchive $zip, string $from, string $to, ?Landlord $landlord): void
    {
        $rows = [['ID', 'Check', 'Type', 'Severity', 'Status', 'Detected', 'Last detected', 'Month', 'Landlord', 'Reservation', 'Summary', 'Owner', 'Resolution note', 'Closed by', 'Closed at']];
        $start = CarbonImmutable::parse($from, config('gala.timezone'))->utc();
        $end = CarbonImmutable::parse($to, config('gala.timezone'))->endOfDay()->utc();

        $discrepancies = Discrepancy::where(fn ($q) => $q->whereBetween('detected_at', [$start, $end])->orWhere(fn ($w) => $w->active()))
            ->when($landlord, fn ($q) => $q->where(fn ($w) => $w->where('landlord_id', $landlord->id)->orWhereNull('landlord_id')))
            ->with(['reservation', 'landlord', 'owner', 'resolvedBy'])->orderBy('id')->get();

        foreach ($discrepancies as $d) {
            $rows[] = [$d->id, ReconciliationRunner::CHECKS[$d->check_code] ?? $d->check_code, $d->typeLabel(), $d->severity, $d->status->value,
                Dubai::format($d->detected_at, 'Y-m-d H:i'), Dubai::format($d->last_detected_at, 'Y-m-d H:i'), $d->period, $d->landlord?->code,
                $d->reservation?->hostaway_reservation_id, $d->summary, $d->owner?->name, $d->resolution_note, $d->resolvedBy?->name,
                $d->resolved_at ? Dubai::format($d->resolved_at, 'Y-m-d H:i') : ''];
        }
        $this->add($zip, 'reconciliation/discrepancies.csv', $this->csv($rows));

        $run = ReconciliationRun::whereNotNull('finished_at')->latest('id')->first();
        $checks = [['Check', 'Result', 'Checked', 'Open discrepancies', 'Note', 'Run finished (Dubai)']];
        foreach ($run?->results ?? [] as $result) {
            $checks[] = [$result['label'], $result['status'], $result['checked'], $result['open'], $result['note'] ?? '', Dubai::format($run->finished_at, 'Y-m-d H:i')];
        }
        $this->add($zip, 'reconciliation/latest-run.csv', $this->csv($checks));
    }

    // ---- Helpers ------------------------------------------------------------------------------

    /** @return list<array{0: string, 1: string}> file in the pack, sha256 */
    private function attachments(ZipArchive $zip, $attachments, string $folder, string $ref): array
    {
        $files = [];

        foreach ($attachments as $attachment) {
            $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $attachment->original_name);
            $file = "{$folder}/{$ref}_{$attachment->id}_{$name}";

            if (Storage::disk($attachment->disk)->exists($attachment->path)) {
                $this->add($zip, $file, Storage::disk($attachment->disk)->get($attachment->path));
                $files[] = [$file, $attachment->sha256];
            } else {
                $this->missing[] = "{$ref}: attachment {$attachment->original_name} is missing";
                $files[] = ['MISSING', $attachment->sha256];
            }
        }

        return $files;
    }

    private function add(ZipArchive $zip, string $file, string $content): void
    {
        $zip->addFromString($file, $content);
        $this->manifest[$file] = ['bytes' => strlen($content), 'sha256' => hash('sha256', $content)];
    }

    /** RFC 4180, with a UTF-8 mark so spreadsheets open Arabic and accented names correctly. */
    private function csv(array $rows): string
    {
        return "\xEF\xBB\xBF".implode("\r\n", array_map(fn (array $row) => implode(',', array_map(function ($cell) {
            $cell = (string) ($cell ?? '');
            // A cell starting with =, +, - or @ would run as a formula in a spreadsheet.
            if ($cell !== '' && in_array($cell[0], ['=', '+', '@'], true)) {
                $cell = "'".$cell;
            }

            return '"'.str_replace('"', '""', $cell).'"';
        }, $row)), $rows))."\r\n";
    }

    private function readme(string $from, string $to, ?Landlord $landlord): string
    {
        $scope = $landlord ? "{$landlord->code} {$landlord->legal_name}" : 'All landlords and Gala Guests Vacation Homes';
        $missing = $this->missing === [] ? 'None.' : implode("\r\n", array_map(fn ($m) => '  - '.$m, $this->missing));

        return implode("\r\n", [
            'Gala Guests Accounting: audit pack',
            '',
            "Scope:     {$scope}",
            "Range:     {$from} to {$to} (dates in Dubai time)",
            'Generated: '.Dubai::now()->format('Y-m-d H:i').' Dubai time'.(auth()->user() ? ' by '.auth()->user()->name : ''),
            '',
            'documents/            Every tax invoice and credit note issued in the range, exactly as issued.',
            'registers/            The serial register of each series, with the hash of each document and PDF.',
            'journals/             Every journal dated in the range, line by line, per set of books.',
            'trial-balance/        Trial balance per set of books as of the end date.',
            'statements/           Owner statements: one line per landlord-month from the ledger, and the PDF of each finalised statement.',
            'payout-proofs/        Payouts to landlords in the range, with the proof of each transfer.',
            $landlord ? '' : 'vat/                  Gala Guests\' VAT return figures per quarter, the lines behind each box, and the tie-out to the ledger.',
            $landlord ? '' : 'expense-attachments/  Gala Guests\' company expenses posted in the range, with the supplier invoices.',
            $landlord ? '' : 'bank/                 Per bank account: the reconciliation statement (PDF and workbook), the cycles and who locked them, every statement file as uploaded, expected vs received, OTA ageing, the income audit, missing money and variances.',
            'reconciliation/       Discrepancies raised in the range or still open, and the latest run of the checks.',
            'manifest.csv          Every file in this pack with its size and SHA-256.',
            '',
            'Files that should be here but could not be found:',
            $missing,
            '',
        ]);
    }
}
