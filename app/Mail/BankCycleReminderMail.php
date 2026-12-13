<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/** Tells the accountants which bank statements are due today or overdue. Carries no balances and no account numbers. */
class BankCycleReminderMail extends Mailable
{
    use Queueable;

    /**
     * @param  Collection<int, array{account: string, cycle: string, dates: string, overdue: bool, days_late: int}>  $cycles
     */
    public function __construct(public Collection $cycles) {}

    public function envelope(): Envelope
    {
        $overdue = $this->cycles->where('overdue', true)->count();

        return new Envelope(subject: $overdue ? "Bank statements overdue: {$overdue}" : 'Bank statement due: '.$this->cycles->pluck('cycle')->unique()->implode(', '));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.bank-cycle-reminder', with: ['cycles' => $this->cycles, 'url' => route('bank.upload')]);
    }
}
