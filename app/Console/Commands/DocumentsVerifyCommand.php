<?php

namespace App\Console\Commands;

use App\Services\Documents\DocumentVerifier;
use Illuminate\Console\Command;

class DocumentsVerifyCommand extends Command
{
    protected $signature = 'documents:verify';

    protected $description = 'Check serial sequences, hash chains and stored PDFs of every tax invoice and credit note';

    public function handle(DocumentVerifier $verifier): int
    {
        $result = $verifier->verify();

        foreach ($result['problems'] as $problem) {
            $this->error($problem);
        }

        $this->line("{$result['documents']} document(s) in {$result['series']} series checked.");

        if ($result['problems'] !== []) {
            return self::FAILURE;
        }

        $this->info('No gaps, no duplicates, every hash matches.');

        return self::SUCCESS;
    }
}
