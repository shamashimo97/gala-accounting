<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\BankAccount;
use App\Models\BankCycle;
use App\Models\BankLine;
use App\Models\Channel;
use App\Models\Company;
use App\Models\ExpectedMovement;
use App\Models\FinanceFieldMapping;
use App\Models\Landlord;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Bank\BankAccounts;
use App\Services\Bank\BankCycles;
use App\Services\Bank\BankMatching;
use App\Services\Bank\BankStatements;
use App\Services\Bank\ExpectedMovements;
use App\Services\Documents\ConversionService;
use App\Services\Documents\ProFormaService;
use App\Services\Expenses\ExpenseService;
use App\Services\Expenses\SupplierService;
use App\Services\Hostaway\ReservationImporter;
use App\Services\MasterData\FeeAgreementService;
use App\Services\MasterData\ListingMappingService;
use App\Services\Reconciliation\StatementImporter;
use App\Services\Statements\PayoutService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Demo data for the Bank module: three channels (Airbnb, Booking.com, Expedia), two bank accounts and
 * October 2026 as a full month of three cycles, uploaded, matched, reconciled to zero and locked. The first
 * cycle of November is uploaded and left open, so the match review, the variance flow (a short-paid Expedia
 * payout), the transfer pair and the unexpected queue have something in them.
 *
 *     php artisan db:seed --class=BankDemoSeeder
 *
 * Only for an empty, non-production database: it never runs where reservations or bank accounts exist.
 * Everything goes through the same services the screens use; the clock is moved day by day while it runs.
 */
class BankDemoSeeder extends Seeder
{
    private User $accountant;

    /** @var array<string, int> running statement balance per account name, in fils */
    private array $balance = [];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('The bank demo is never seeded in production.');
        }
        if (Reservation::exists() || BankAccount::exists()) {
            $this->command?->warn('Bank demo skipped: this database already has reservations or bank accounts.');

            return;
        }

        $clock = Carbon::getTestNow();
        try {
            $this->seed();
        } finally {
            Carbon::setTestNow($clock);
        }
    }

    private function at(string $dubaiTime): void
    {
        Carbon::setTestNow(CarbonImmutable::parse($dubaiTime, 'Asia/Dubai'));
    }

    private function seed(): void
    {
        $this->at('2026-10-01 08:00');
        $this->accountant = User::factory()->withTwoFactor()->create(['name' => 'Demo Accountant', 'email' => 'demo.accountant@galaguests.example', 'role' => Role::Accountant, 'password' => Str::password(32)]);
        auth()->setUser($this->accountant);

        $company = Company::current();
        if (blank($company->trn)) {
            $company->update(['legal_name' => 'Gala Guests Vacation Homes', 'trn' => '100200300400003', 'address' => 'Office 12, Bay Square, Business Bay, Dubai, UAE', 'email' => 'accounts@galaguests.example', 'phone' => '+97140000000']);
        }
        FinanceFieldMapping::firstOrCreate(['hostaway_name' => 'tourismfee'], ['code' => 'tourism_dirham']);
        // Demo payout timing: Booking.com pays three days after check-out. Airbnb and Expedia keep the defaults.
        Channel::where('code', 'booking_com')->update(['payout_basis' => 'check_out', 'payout_days' => 3]);

        $accounts = app(BankAccounts::class);
        $client = $accounts->create(['name' => 'ENBD Client Money', 'bank' => 'Emirates NBD', 'iban' => 'AE07 0331 2345 6789 0123 456', 'currency' => 'AED', 'type' => 'client_money', 'opening_balance' => '0.00', 'opening_date' => '2026-10-01'], $this->accountant);
        $operating = $accounts->create(['name' => 'ENBD Operating', 'bank' => 'Emirates NBD', 'iban' => 'AE07 0331 2345 6789 0999 111', 'currency' => 'AED', 'type' => 'operating', 'opening_balance' => '25000.00', 'opening_date' => '2026-10-01'], $this->accountant);
        $this->balance = [$client->name => 0, $operating->name => 2500000];

        // ---- Two landlords, three units, nine stays on three channels ---------------------------------
        $units = [$this->unit('Marina Heights 1204'), $this->unit('Downtown Views 3308'), null];
        $units[2] = $this->unit('Marina Heights 0907', $units[0]->landlord);

        $stays = [ // key => [unit, Hostaway channel id, channel name, confirmation code, arrive, leave, base rate]
            'A1' => [0, 2018, 'airbnbOfficial', 'HMDEMO01', '2026-10-02', '2026-10-05', 1500],
            'A2' => [1, 2018, 'airbnbOfficial', 'HMDEMO02', '2026-10-06', '2026-10-10', 2000],
            'A3' => [2, 2018, 'airbnbOfficial', 'HMDEMO03', '2026-10-13', '2026-10-16', 1800],
            'A4' => [0, 2018, 'airbnbOfficial', 'HMDEMO04', '2026-10-22', '2026-10-26', 2200],
            'B1' => [1, 2005, 'bookingcom', 'BK4410001', '2026-10-03', '2026-10-06', 1600],
            'B2' => [2, 2005, 'bookingcom', 'BK4410002', '2026-10-08', '2026-10-12', 2100],
            'B3' => [0, 2005, 'bookingcom', 'BK4410003', '2026-10-17', '2026-10-20', 1900],
            'E1' => [2, 2007, 'expedia', 'EXP880001', '2026-10-01', '2026-10-04', 1700],
            'E2' => [1, 2007, 'expedia', 'EXP880002', '2026-10-09', '2026-10-13', 2300],
        ];
        $reservations = [];
        $n = 700100;
        foreach ($stays as $key => [$unit, $channelId, $channelName, $code, $arrive, $leave, $base]) {
            $reservations[$key] = $this->book($units[$unit], ++$n, $channelId, $channelName, $code, $arrive, $leave, $base);
        }

        // ---- A supplier bill for the operating account ------------------------------------------------
        $this->at('2026-10-02 10:00');
        $supplier = app(SupplierService::class)->save(['name' => 'Bay Square Offices LLC', 'country' => 'ae', 'emirate' => 'Dubai', 'trn' => '100 4000 5000 6003']);
        $expenses = app(ExpenseService::class);
        $expenses->post($expenses->saveDraft(['supplier_id' => $supplier->id, 'supplier_invoice_no' => 'BSQ-1001', 'invoice_date' => '2026-10-01',
            'lines' => [['description' => 'Office rent, October', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '1000.00', 'vat' => '50.00']]], null,
            UploadedFile::fake()->createWithContent('bsq-1001.pdf', '%PDF-1.4 demo supplier invoice BSQ-1001')));

        // ---- The month, day by day: date-of-supply entries at 02:30, conversion at 03:00 --------------
        $payoutRecorded = false;
        for ($day = CarbonImmutable::parse('2026-10-01'); $day->toDateString() <= '2026-11-11'; $day = $day->addDay()) {
            $date = $day->toDateString();
            $this->at($date.' 02:30');
            foreach ($reservations as $reservation) {
                if ($reservation->check_in->toDateString() === $date) {
                    app(ProFormaService::class)->sync($reservation->fresh());
                }
            }
            $this->at($date.' 03:00');
            app(ConversionService::class)->run();

            // The accountant pays a landlord on 28 October and records it, with the proof, the same day.
            if ($date === '2026-10-28' && ! $payoutRecorded) {
                $this->at($date.' 11:00');
                app(PayoutService::class)->record($units[0]->landlord->fresh(), ['amount' => '1000.00', 'paid_on' => $date, 'bank_reference' => 'TRF-DEMO-2810', 'bank' => $client->glCode()],
                    UploadedFile::fake()->createWithContent('transfer-2810.pdf', '%PDF-1.4 demo proof of transfer'));
                $payoutRecorded = true;
            }
        }

        // Booking.com sends a payout report: two reservations in one transfer.
        $this->at('2026-10-15 09:00');
        app(ExpectedMovements::class)->sync();
        $net = fn (string $key) => Money::fils(ExpectedMovement::where('reservation_id', $reservations[$key]->id)->sole()->expected_net);
        $d = fn (int $fils) => Money::decimal($fils);
        app(StatementImporter::class)->importChannelPayouts(Channel::where('code', 'booking_com')->sole(), UploadedFile::fake()->createWithContent('booking-payout-BDC-778812.csv',
            "Date,Confirmation Code,Amount,Payout ID\n2026-10-15,BK4410001,{$d($net('B1'))},BDC-778812\n2026-10-15,BK4410002,{$d($net('B2'))},BDC-778812\n"));

        // ---- October: three cycles, each uploaded the day after it ends, matched and locked -----------
        $october = [
            1 => ['2026-10-11 09:30',
                [['2026-10-03', 'AIRBNB PAYMENTS UK LTD HMDEMO01', 'ABNB-30011', $net('A1')], ['2026-10-07', 'AIRBNB PAYMENTS UK LTD HMDEMO02', 'ABNB-30012', $net('A2')]],
                [['2026-10-05', 'BAY SQUARE OFFICES BSQ-1001', 'CHQ-000311', -105000], ['2026-10-10', 'MONTHLY ACCOUNT FEE', '', -2500]]],
            2 => ['2026-10-21 09:30',
                [['2026-10-14', 'AIRBNB PAYMENTS UK LTD HMDEMO03', 'ABNB-30013', $net('A3')], ['2026-10-15', 'BOOKING.COM BV PAYOUT BDC-778812', 'BDC-778812', $net('B1') + $net('B2')]],
                [['2026-10-15', 'DU TELECOM BILL PAYMENT', 'DU-99120', -31500]]],
            3 => ['2026-11-01 09:30',
                [['2026-10-23', 'BOOKING.COM BV PAYOUT', 'BDC-779340', $net('B3')], ['2026-10-23', 'AIRBNB PAYMENTS UK LTD HMDEMO04', 'ABNB-30014', $net('A4')], ['2026-10-28', 'OUTWARD TRANSFER TRF-DEMO-2810', 'TRF-DEMO-2810', -100000]],
                [['2026-10-31', 'MONTHLY ACCOUNT FEE', '', -2500]]],
        ];

        $cycles = app(BankCycles::class);
        foreach ($october as $number => [$when, $clientLines, $operatingLines]) {
            $this->at($when);
            foreach ([[$client, $clientLines], [$operating, $operatingLines]] as [$account, $lines]) {
                $this->upload($account, $lines, Str::slug($account->name)."-2026-10-c{$number}.csv");
                $this->settle($account);
                $cycle = BankCycle::where('bank_account_id', $account->id)->where('period', '2026-10')->where('number', $number)->sole();
                $cycles->lock($cycle->fresh(), $this->accountant);
            }
        }

        // ---- November, first cycle: uploaded and left for you to match --------------------------------
        $this->at('2026-11-11 09:30');
        app(ExpectedMovements::class)->sync();
        $fees = Money::fils(ExpectedMovement::where('key', 'fee:2026-10')->value('expected_net') ?? 0);
        $this->upload($client, array_values(array_filter([
            $fees > 0 ? ['2026-11-03', 'TRANSFER TO OPERATING ACCOUNT FEES OCT', 'IBT-110301', -$fees] : null,
            ['2026-11-04', 'EXPEDIA INC PAYMENT EXP880001', 'EXPD-551870', $net('E1') - 5600],  // short-paid by 56.00
            ['2026-11-06', 'CASH DEPOSIT ATM 0442', 'CD-0442', 50000],                           // nobody expected this
            ['2026-11-09', 'EXPEDIA INC PAYMENT EXP880002', 'EXPD-551988', $net('E2')],
        ])), 'enbd-client-money-2026-11-c1.csv');
        $this->upload($operating, array_values(array_filter([
            $fees > 0 ? ['2026-11-03', 'TRANSFER FROM CLIENT ACCOUNT FEES OCT', 'IBT-110301', $fees] : null,
            ['2026-11-10', 'MONTHLY ACCOUNT FEE', '', -2500],
        ])), 'enbd-operating-2026-11-c1.csv');
        app(BankMatching::class)->suggestForAccount($client);
        $cycles->refreshAccount($client);
        $cycles->refreshAccount($operating);

        $this->command?->info('Bank demo seeded: October 2026 is uploaded, matched and locked on both accounts (6 cycles).');
        $this->command?->info('November C1 is uploaded and open: '.BankLine::where('status', '!=', 'matched')->count().' lines wait in Match review.');
        $this->command?->info('Sign in with your own user. The demo accountant has a random password that is not shown anywhere.');
    }

    /** A property that is complete for invoicing, with a mapped listing, a confirmed fee agreement and payout bank details. */
    private function unit(string $name, ?Landlord $landlord = null): Property
    {
        $landlord ??= Landlord::factory()->create([
            'bank_name' => 'Emirates NBD', 'bank_iban' => 'AE070331234567890123456',
            'id_document_type' => 'emirates_id', 'id_document_ref' => 'DOC-'.Str::upper(Str::random(8)),
        ]);
        $landlord->update(['bank_account_name' => $landlord->legal_name]);

        $property = Property::factory()->create(['landlord_id' => $landlord->id]);
        $property->update(['title_deed_no' => 'TD-'.$property->id, 'dtcm_permit_no' => 'DTCM-'.$property->id]);

        $listings = app(ListingMappingService::class);
        $listings->map($listings->register(419000 + $property->id, $name), $property);
        app(FeeAgreementService::class)->set($property, ['fee_percent' => '20.00', 'fee_basis' => 'net_of_ota_and_pass_through', 'vat_mode' => 'exclusive', 'valid_from' => '2026-01-01'], $this->accountant);

        return $property->fresh();
    }

    private function book(Property $property, int $id, int $channelId, string $channelName, string $code, string $arrive, string $leave, int $base): Reservation
    {
        $nights = (int) CarbonImmutable::parse($arrive)->diffInDays($leave);
        $total = $base + 300 + 60;
        $finance = [
            ['name' => 'baseRate', 'type' => 'price', 'title' => 'Base rate', 'total' => $base],
            ['name' => 'cleaningFee', 'type' => 'fee', 'title' => 'Cleaning fee', 'total' => 300],
            ['name' => 'tourismFee', 'type' => 'tax', 'title' => 'Tourism Dirham', 'total' => 60],
            ['name' => 'hostChannelFee', 'type' => 'commissions', 'title' => 'Host channel fee', 'total' => round($total * 0.15, 2)],
        ];

        app(ReservationImporter::class)->import([
            'id' => $id, 'hostawayReservationId' => $id, 'listingMapId' => 419000 + $property->id, 'listingName' => 'Listing '.$property->id,
            'channelId' => $channelId, 'channelName' => $channelName, 'channelReservationId' => $code, 'status' => 'new',
            'guestName' => fake()->name(), 'guestEmail' => "guest{$id}@example.com", 'phone' => '+971500000000', 'guestAddress' => 'Demo address',
            'numberOfGuests' => 2, 'reservationDate' => '2026-09-20 08:15:00', 'arrivalDate' => $arrive, 'departureDate' => $leave, 'nights' => $nights,
            'currency' => 'AED', 'totalPrice' => $total, 'latestActivityOn' => '2026-09-20 08:15:00',
            'financeField' => array_map(fn ($f, $i) => $f + ['id' => $i + 1, 'isDeleted' => 0, 'isIncludedInTotalPrice' => 1], $finance, array_keys($finance)),
        ], 'demo');

        return Reservation::where('hostaway_reservation_id', $id)->firstOrFail();
    }

    /**
     * Build a CSV statement that carries on from the account's last balance, preview it and commit it.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: int}>  $lines  date, description, reference, amount in fils
     */
    private function upload(BankAccount $account, array $lines, string $name): void
    {
        $rows = ['Date,Description,Reference,Amount,Balance'];
        if ($lines === []) {
            return;
        }
        foreach ($lines as [$date, $description, $reference, $amount]) {
            $this->balance[$account->name] += $amount;
            $rows[] = implode(',', [$date, '"'.$description.'"', $reference, Money::decimal($amount), Money::decimal($this->balance[$account->name])]);
        }

        $statements = app(BankStatements::class);
        $import = $statements->preview($account, UploadedFile::fake()->createWithContent($name, implode("\r\n", $rows)));
        if (! ($import->preview['can_commit'] ?? false)) {
            throw new RuntimeException("Demo statement {$name} did not pass its checks: ".json_encode($import->preview['checks'] ?? $import->preview['error'] ?? null));
        }
        $statements->confirm($import, $this->accountant);
    }

    /** Confirm what was matched, and explain what nothing was expecting, the way a person would in Match review. */
    private function settle(BankAccount $account): void
    {
        $matching = app(BankMatching::class);
        $matching->confirmMany(BankLine::where('bank_account_id', $account->id)->where('status', 'suggested')->orderBy('id')->get(), $this->accountant);

        foreach (BankLine::where('bank_account_id', $account->id)->where('status', 'unmatched')->orderBy('id')->get() as $line) {
            $plan = match (true) {
                $line->suggestion !== null => null,
                str_contains($line->description, 'ACCOUNT FEE') => ['explanations' => [['category' => 'bank_charges', 'note' => 'Monthly account fee', 'save_rule' => 'MONTHLY ACCOUNT FEE']]],
                default => ['explanations' => [['category' => 'other', 'gl_account' => '6090', 'note' => Str::title(Str::lower($line->description))]]],
            };
            $matching->confirm($line, $plan, $this->accountant);
        }
    }
}
