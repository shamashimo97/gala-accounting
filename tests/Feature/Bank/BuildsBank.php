<?php

namespace Tests\Feature\Bank;

use App\Enums\Role;
use App\Models\BankAccount;
use App\Models\BankCycle;
use App\Models\BankLine;
use App\Models\Landlord;
use App\Models\Reservation;
use App\Models\StatementImport;
use App\Models\User;
use App\Services\Bank\BankAccounts;
use App\Services\Bank\BankCycles;
use App\Services\Bank\BankMatching;
use App\Services\Bank\BankStatements;
use App\Services\Documents\ProFormaService;
use App\Services\Ledger\LedgerReports;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Documents\BuildsInvoicing;

/** Bank accounts, statements and stays for the Bank module tests. */
trait BuildsBank
{
    use BuildsInvoicing;

    protected User $accountant;

    protected User $owner;

    protected BankAccount $client;

    protected BankAccount $operating;

    protected function setUpBank(): void
    {
        $this->at('2026-10-01 09:00');
        Storage::fake('local');
        $this->setUpInvoicing();
        $this->owner = $this->userWithRole(Role::SuperAdmin);
        $this->accountant = $this->userWithRole(Role::Accountant);
        $this->actingAs($this->accountant);

        $accounts = app(BankAccounts::class);
        $this->client = $accounts->create(['name' => 'ENBD Client Money', 'bank' => 'Emirates NBD', 'iban' => 'AE07 0331 2345 6789 0123 456', 'currency' => 'AED',
            'type' => 'client_money', 'opening_balance' => '0', 'opening_date' => '2026-10-01'], $this->accountant);
        $this->operating = $accounts->create(['name' => 'ENBD Operating', 'bank' => 'Emirates NBD', 'iban' => 'AE07 0331 2345 6789 0999 111', 'currency' => 'AED',
            'type' => 'operating', 'opening_balance' => '10000.00', 'opening_date' => '2026-10-01'], $this->accountant);
    }

    protected function at(string $dubaiTime): void
    {
        $this->travelTo(CarbonImmutable::parse($dubaiTime, 'Asia/Dubai'));
    }

    /** A stay that has reached its date of supply. Default money: guest paid 2,360.00, channel owes 2,006.00. */
    protected function stay(int $id, ?Landlord $landlord = null, string $arrive = '2026-10-05', string $leave = '2026-10-09', array $overrides = []): Reservation
    {
        $property = $this->unit(landlord: $landlord);
        $property->landlord->update(['bank_name' => 'Emirates NBD', 'bank_account_name' => $property->landlord->legal_name, 'bank_iban' => 'AE070331234567890123456']);

        $now = now();
        $reservation = $this->book($property, $id, $overrides + ['arrivalDate' => $arrive, 'departureDate' => $leave]);
        $this->at($arrive.' 02:30');
        app(ProFormaService::class)->sync($reservation);
        $this->travelTo($now->max(now()));

        return $reservation->fresh();
    }

    /**
     * A CSV statement with a running balance.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $lines  date, description, reference, amount
     */
    protected function csv(string $opening, array $lines, string $name = 'statement.csv'): UploadedFile
    {
        $balance = Money::fils($opening);
        $rows = ['Date,Description,Reference,Amount,Balance'];
        foreach ($lines as [$date, $description, $reference, $amount]) {
            $balance += Money::fils($amount);
            $rows[] = implode(',', [$date, '"'.$description.'"', $reference, $amount, Money::decimal($balance)]);
        }

        return UploadedFile::fake()->createWithContent($name, implode("\r\n", $rows));
    }

    protected function preview(BankAccount $account, UploadedFile $file, array $input = []): StatementImport
    {
        return app(BankStatements::class)->preview($account, $file, $input);
    }

    /** Preview and commit in one go. */
    protected function upload(BankAccount $account, string $opening, array $lines, string $name = 'statement.csv'): StatementImport
    {
        $import = $this->preview($account, $this->csv($opening, $lines, $name));
        $this->assertTrue($import->preview['can_commit'], json_encode($import->preview['checks'] ?? $import->preview['error']));

        return app(BankStatements::class)->confirm($import, $this->accountant);
    }

    protected function line(BankAccount $account, string $amount, ?string $date = null): BankLine
    {
        return BankLine::where('bank_account_id', $account->id)->where('amount', $amount)->when($date, fn ($q) => $q->whereDate('booked_on', $date))->orderBy('id')->firstOrFail();
    }

    protected function cycle(BankAccount $account, string $period, int $number): BankCycle
    {
        return BankCycle::where('bank_account_id', $account->id)->where('period', $period)->where('number', $number)->firstOrFail();
    }

    protected function matching(): BankMatching
    {
        return app(BankMatching::class);
    }

    protected function cycles(): BankCycles
    {
        return app(BankCycles::class);
    }

    /** Balance of a Gala ledger account as a decimal string (debit positive). */
    protected function gl(string $code, array $dimension = []): string
    {
        return Money::decimal(app(LedgerReports::class)->balance('gala', $code, null, null, $dimension));
    }
}
