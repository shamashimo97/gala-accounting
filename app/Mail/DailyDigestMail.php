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
        return new Envelope(subject: self::subjectFor($this->digest));
    }

    /** The subject alone should tell the Owner whether to open it today, and for what. */
    public static function subjectFor(array $digest): string
    {
        $date = CarbonImmutable::parse($digest['date'])->format('D d M');
        $n = (int) $digest['attention'];

        if ($n === 0) {
            return "✅ Gala Accounting: all clear · {$date}";
        }

        $areas = collect($digest['sections'])->pluck('title')
            ->reject(fn ($t) => in_array($t, ['Overnight', 'AI assistant (MCP)'], true))
            ->implode(', ');

        return "⚠️ Gala Accounting: {$n} ".($n === 1 ? 'thing needs' : 'things need')." you today ({$areas}) · {$date}";
    }

    public function content(): Content
    {
        return new Content(view: 'mail.daily-digest', with: ['digest' => $this->digest, 'url' => route('dashboard')]);
    }
}
