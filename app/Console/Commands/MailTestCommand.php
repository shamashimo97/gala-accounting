<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

class MailTestCommand extends Command
{
    protected $signature = 'gala:mail-test {to : Address to send the test email to}';

    protected $description = 'Send one test email with the configured mailer and say whether it went';

    public function handle(): int
    {
        $mailer = config('mail.default');

        try {
            Mail::raw("This is a test from Gala Guests Accounting.\n\nMailer: {$mailer}\nSent: ".now()->toDateTimeString(), function ($m) {
                $m->to($this->argument('to'))->subject('Gala Guests Accounting: test email');
            });
        } catch (Throwable $e) {
            $this->error("Not sent with mailer '{$mailer}': ".$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Sent with mailer '{$mailer}' from ".config('mail.from.address').' to '.$this->argument('to').'.');

        return self::SUCCESS;
    }
}
