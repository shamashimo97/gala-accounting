<?php

namespace App\Services\Ledger;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\PeriodLock;
use App\Services\PeriodLocks;
use App\Support\AuditContext;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The only way to write a journal entry.
 *
 * [RULE] Mirror rule: an entry in Gala Guests' book that touches Client Money for a landlord is posted
 * in the same database transaction as an entry in that landlord's book that touches Due from Gala
 * Guests, for the same amount in the opposite direction, sharing a pair_id. postGala() and
 * postLandlord() refuse those two accounts, so one side can never be posted without the other.
 *
 * [RULE] Entries are never edited or deleted. reverse() posts the opposite entry and links it.
 *
 * Amounts are integer fils. A line is ['account' => code, 'debit' => fils] or ['account' => code,
 * 'credit' => fils], with landlord_id / channel_id where the account needs one.
 */
class JournalPairService
{
    public function __construct(
        private PeriodLocks $locks,
        private LedgerReports $reports,
    ) {}

    /** A debit line; a negative amount becomes a credit. Zero amounts are dropped by the poster. */
    public static function dr(string $account, int $fils, array $extra = []): array
    {
        return ['account' => $account, $fils >= 0 ? 'debit' : 'credit' => abs($fils)] + $extra;
    }

    /** A credit line; a negative amount becomes a debit. */
    public static function cr(string $account, int $fils, array $extra = []): array
    {
        return ['account' => $account, $fils >= 0 ? 'credit' : 'debit' => abs($fils)] + $extra;
    }

    /**
     * Post both sides of a client-money movement.
     *
     * @return array{gala: JournalEntry, landlord: JournalEntry}
     */
    public function postPair(Landlord $landlord, string $date, string $stage, string $description, array $galaLines, array $landlordLines, array $context = []): array
    {
        $galaLines = $this->clean($galaLines);
        $landlordLines = $this->clean($landlordLines);

        $clientMoney = 0;
        foreach ($galaLines as $line) {
            if ($line['account'] === Account::CLIENT_MONEY) {
                if (($line['landlord_id'] ?? null) !== $landlord->id) {
                    throw new LogicException('A paired entry may only touch the Client Money of its own landlord.');
                }
                $clientMoney += ($line['credit'] ?? 0) - ($line['debit'] ?? 0);
            }
        }

        $due = 0;
        foreach ($landlordLines as $line) {
            if ($line['account'] === Account::DUE_FROM_GALA) {
                $due += ($line['debit'] ?? 0) - ($line['credit'] ?? 0);
            }
        }

        if ($clientMoney === 0 || $clientMoney !== $due) {
            throw new LogicException(sprintf(
                'Mirror rule: Client Money moves by %s in Gala\'s book but Due from Gala Guests moves by %s in the landlord\'s book.',
                Money::decimal($clientMoney), Money::decimal($due),
            ));
        }

        return DB::transaction(function () use ($landlord, $date, $stage, $description, $galaLines, $landlordLines, $context) {
            $pair = (string) Str::uuid();

            $entries = [
                'gala' => $this->write(Account::GALA, null, JournalEntry::POSTED, $date, $stage, $description, $galaLines, ['pair_id' => $pair] + $context),
                'landlord' => $this->write(Account::LANDLORD, $landlord, JournalEntry::POSTED, $date, $stage, $description, $landlordLines, ['pair_id' => $pair] + $context),
            ];

            $this->assertMirror($landlord);

            return $entries;
        });
    }

    /** An entry in Gala's book only. Client Money is refused: use postPair(). */
    public function postGala(string $date, string $stage, string $description, array $lines, array $context = []): JournalEntry
    {
        $lines = $this->clean($lines);
        $this->refuse($lines, Account::CLIENT_MONEY, 'Client Money');

        return DB::transaction(fn () => $this->write(Account::GALA, null, JournalEntry::POSTED, $date, $stage, $description, $lines, $context));
    }

    /** An entry in one landlord's book only. Due from Gala Guests is refused: use postPair(). */
    public function postLandlord(Landlord $landlord, string $date, string $stage, string $description, array $lines, array $context = []): JournalEntry
    {
        $lines = $this->clean($lines);
        $this->refuse($lines, Account::DUE_FROM_GALA, 'Due from Gala Guests');

        return DB::transaction(fn () => $this->write(Account::LANDLORD, $landlord, JournalEntry::POSTED, $date, $stage, $description, $lines, $context));
    }

    /**
     * A memorandum entry in both books: a numbered, dated trace of a stage that moves no money.
     *
     * @return array{gala: JournalEntry, landlord: JournalEntry}
     */
    public function memoPair(Landlord $landlord, string $date, string $stage, string $galaText, string $landlordText, array $context = []): array
    {
        return DB::transaction(function () use ($landlord, $date, $stage, $galaText, $landlordText, $context) {
            $pair = (string) Str::uuid();
            [$galaAmount, $landlordAmount] = [$context['gala_amount'] ?? null, $context['landlord_amount'] ?? null];
            unset($context['gala_amount'], $context['landlord_amount']);

            return [
                'gala' => $this->write(Account::GALA, null, JournalEntry::MEMO, $date, $stage, $galaText, [], ['pair_id' => $pair, 'amount' => $galaAmount] + $context),
                'landlord' => $this->write(Account::LANDLORD, $landlord, JournalEntry::MEMO, $date, $stage, $landlordText, [], ['pair_id' => $pair, 'amount' => $landlordAmount] + $context),
            ];
        });
    }

    /** A memorandum entry in one book only (for example: the agent has received the funds). */
    public function memo(string $book, ?Landlord $landlord, string $date, string $stage, string $text, array $context = []): JournalEntry
    {
        return DB::transaction(fn () => $this->write($book, $landlord, JournalEntry::MEMO, $date, $stage, $text, [], $context));
    }

    /**
     * Reverse an entry. If it belongs to a pair, the other side is reversed with it, in the same
     * transaction, and the two reversals form a pair of their own.
     *
     * @return list<JournalEntry> the reversal entries
     */
    public function reverse(JournalEntry $entry, string $date, string $stage, string $description, array $context = []): array
    {
        return DB::transaction(function () use ($entry, $date, $stage, $description, $context) {
            $originals = $entry->pair_id
                ? JournalEntry::where('pair_id', $entry->pair_id)->orderBy('id')->get()
                : collect([$entry]);

            $pair = $originals->count() > 1 ? (string) Str::uuid() : null;
            $reversals = [];

            foreach ($originals as $original) {
                if ($original->reverses_id !== null) {
                    throw new LogicException("{$original->ref} is itself a reversal and cannot be reversed. Post a new entry instead.");
                }
                if ($original->reversal()->exists()) {
                    throw new LogicException("{$original->ref} has already been reversed.");
                }

                $lines = $original->lines->map(fn ($line) => [
                    'account' => $line->account->code,
                    'debit' => Money::fils($line->credit),
                    'credit' => Money::fils($line->debit),
                    'landlord_id' => $line->landlord_id,
                    'channel_id' => $line->channel_id,
                    'tax_code' => $line->tax_code,
                    'description' => $line->description,
                ])->all();

                $reversals[] = $this->write($original->book, $original->landlord, $original->kind, $date, $stage, $description, $this->clean($lines), [
                    'pair_id' => $pair,
                    'reverses_id' => $original->id,
                    'reservation_id' => $original->reservation_id,
                    'document_id' => $context['document_id'] ?? $original->document_id,
                    'amount' => $original->amount,
                    'details' => ['reverses' => $original->ref] + ($context['details'] ?? []),
                ] + array_diff_key($context, ['details' => 1, 'document_id' => 1]));
            }

            $originals->pluck('landlord')->filter()->unique('id')->each(fn (Landlord $l) => $this->assertMirror($l));

            return $reversals;
        });
    }

    // ------------------------------------------------------------------------------------------

    private function write(string $book, ?Landlord $landlord, string $kind, string $date, string $stage, string $description, array $lines, array $context): JournalEntry
    {
        if (! isset(JournalEntry::STAGES[$stage])) {
            throw new LogicException("Unknown stage {$stage}.");
        }

        if ($kind === JournalEntry::POSTED) {
            $debits = array_sum(array_column($lines, 'debit'));
            $credits = array_sum(array_column($lines, 'credit'));

            if ($lines === [] || $debits !== $credits) {
                throw new LogicException(sprintf('Journal does not balance: debits %s, credits %s.', Money::decimal($debits), Money::decimal($credits)));
            }

            // [RULE] Nothing is posted into a locked period.
            $this->locks->assertOpen($date);
            if ($landlord) {
                $this->locks->assertOpen($date, PeriodLock::ENTITY_LANDLORD, $landlord->id);
            }
        }

        $prefix = ($landlord?->code ?? 'GG').($kind === JournalEntry::MEMO ? '-MEMO' : '-JE');
        $number = $this->next($prefix);

        $entry = JournalEntry::create([
            'book' => $book,
            'landlord_id' => $landlord?->id,
            'kind' => $kind,
            'number' => $number,
            'ref' => sprintf('%s-%06d', $prefix, $number),
            'entry_date' => $date,
            'stage' => $stage,
            'pair_id' => $context['pair_id'] ?? null,
            'reservation_id' => $context['reservation_id'] ?? null,
            'document_id' => $context['document_id'] ?? null,
            'source_type' => $context['source_type'] ?? null,
            'source_id' => $context['source_id'] ?? null,
            'description' => mb_substr($description, 0, 255),
            'amount' => isset($context['amount']) ? (is_int($context['amount']) ? Money::decimal($context['amount']) : $context['amount']) : null,
            'details' => $context['details'] ?? null,
            'reverses_id' => $context['reverses_id'] ?? null,
            'source' => $context['source'] ?? app(AuditContext::class)->source()->value,
            'created_by' => auth()->id(),
            'created_at' => now(),
        ]);

        foreach ($lines as $line) {
            $account = Account::of($book, $line['account']);

            if ($account->dimension === 'landlord' && empty($line['landlord_id'])) {
                throw new LogicException("{$account->name} needs a landlord on every line.");
            }
            if ($account->dimension === 'channel' && empty($line['channel_id'])) {
                throw new LogicException("{$account->name} needs a channel on every line.");
            }

            $entry->lines()->create([
                'account_id' => $account->id,
                'landlord_id' => $account->dimension === 'landlord' ? $line['landlord_id'] : null,
                'channel_id' => $account->dimension === 'channel' ? $line['channel_id'] : null,
                'debit' => Money::decimal($line['debit'] ?? 0),
                'credit' => Money::decimal($line['credit'] ?? 0),
                'tax_code' => $line['tax_code'] ?? null,
                'description' => isset($line['description']) ? mb_substr($line['description'], 0, 255) : null,
            ]);
        }

        return $entry;
    }

    private function next(string $series): int
    {
        DB::table('journal_counters')->insertOrIgnore(['series' => $series, 'last_number' => 0]);
        DB::table('journal_counters')->where('series', $series)->update(['last_number' => DB::raw('last_number + 1')]);

        return (int) DB::table('journal_counters')->where('series', $series)->value('last_number');
    }

    /** Drop zero lines, reject malformed ones, and merge nothing: every line stays as given. */
    private function clean(array $lines): array
    {
        $clean = [];

        foreach ($lines as $line) {
            $debit = $line['debit'] ?? 0;
            $credit = $line['credit'] ?? 0;

            if (! is_int($debit) || ! is_int($credit) || $debit < 0 || $credit < 0 || ($debit > 0 && $credit > 0)) {
                throw new LogicException('A journal line is a whole number of fils on exactly one side.');
            }
            if ($debit === 0 && $credit === 0) {
                continue;
            }

            $clean[] = ['debit' => $debit, 'credit' => $credit] + $line;
        }

        return $clean;
    }

    private function refuse(array $lines, string $code, string $name): void
    {
        if (in_array($code, array_column($lines, 'account'), true)) {
            throw new LogicException("{$name} can only be posted as a mirrored pair, in both books at once.");
        }
    }

    private function assertMirror(Landlord $landlord): void
    {
        $mirror = $this->reports->mirror($landlord);

        if (! $mirror['ok']) {
            throw new LogicException("Mirror check failed for {$landlord->code}: Client Money {$mirror['client_money']}, Due from Gala Guests {$mirror['due_from_gala']}. Nothing was posted.");
        }
    }
}
