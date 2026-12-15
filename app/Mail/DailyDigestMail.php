<?php

namespace App\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The morning digest: counts and links only, no guest data and no account numbers. */
class DailyDigestMail extends Mailable
{
    use Queueable;

    public function __construct(public array $digest) {}

    public function envelope(): Envelope
    {
        $date = CarbonImmutable::parse($this->digest['date'])->format('D d M');
        $n = $this->digest['attention'];

        return new Envelope(subject: "Gala Guests Accounting · {$date} · ".($n ? "{$n} area(s) need attention" : 'All clear'));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.daily-digest', with: ['digest' => $this->digest, 'url' => route('dashboard')]);
    }
}
