<?php

namespace App\Mail;

use App\Models\Landlord;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class LandlordVatPackMail extends Mailable
{
    use Queueable;

    public function __construct(public Landlord $landlord, public array $return, private string $zip, private string $zipName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "VAT pack {$this->return['period']} · {$this->landlord->legal_name}");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.landlord-vat-pack', with: ['landlord' => $this->landlord, 'r' => $this->return]);
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->zip, $this->zipName)->withMime('application/zip')];
    }
}
