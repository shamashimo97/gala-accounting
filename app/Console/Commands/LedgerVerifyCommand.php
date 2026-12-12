<?php

namespace App\Console\Commands;

use App\Models\JournalEntry;
use App\Services\Ledger\LedgerReports;
use Illuminate\Console\Command;

class LedgerVerifyCommand extends Command
{
    protected $signature = 'ledger:verify';

    protected $description = 'Check that every journal balances, every pair is complete, each book balances and client money mirrors each landlord\'s ledger';

    public function handle(LedgerReports $reports): int
    {
        $problems = $reports->integrityProblems();

        if ($problems === []) {
            $this->info(JournalEntry::posted()->count().' posted and '.JournalEntry::where('kind', JournalEntry::MEMO)->count().' memo entries checked. Every book balances and every mirror holds.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return self::FAILURE;
    }
}
