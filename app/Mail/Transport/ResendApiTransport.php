<?php

namespace App\Mail\Transport;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

/**
 * Sends mail through Resend's HTTPS API (port 443) instead of SMTP, which the
 * server's host (DigitalOcean) blocks. Needs no extra package: MAIL_MAILER=resend-api
 * and RESEND_API_KEY, with the From domain verified in Resend.
 */
class ResendApiTransport extends AbstractTransport
{
    public const ENDPOINT = 'https://api.resend.com/emails';

    public function __construct(private readonly ?string $key)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        if (! $this->key) {
            throw new TransportException('RESEND_API_KEY is not set, so mail cannot be sent through Resend.');
        }

        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $envelope = $message->getEnvelope();

        $payload = array_filter([
            'from' => $this->format($envelope->getSender()),
            'to' => array_map($this->format(...), $this->recipients($email, $envelope->getRecipients())),
            'cc' => array_map($this->format(...), $email->getCc()),
            'bcc' => array_map($this->format(...), $email->getBcc()),
            'reply_to' => array_map($this->format(...), $email->getReplyTo()),
            'subject' => (string) $email->getSubject(),
            'html' => $email->getHtmlBody() !== null ? (string) $email->getHtmlBody() : null,
            'text' => $email->getTextBody() !== null ? (string) $email->getTextBody() : null,
            'attachments' => array_map(fn ($part) => [
                'filename' => $part->getFilename() ?? 'attachment',
                'content' => base64_encode($part->getBody()),
            ], $email->getAttachments()),
        ], fn ($v) => $v !== null && $v !== []);

        $response = Http::withToken($this->key)->acceptJson()->timeout(20)->post(self::ENDPOINT, $payload);

        if ($response->failed()) {
            throw new TransportException('Resend refused the email ('.$response->status().'): '.mb_substr($response->body(), 0, 300));
        }

        if ($id = $response->json('id')) {
            $message->setMessageId((string) $id);
        }
    }

    /**
     * Envelope recipients minus Cc/Bcc (those are sent in their own fields).
     *
     * @param  list<Address>  $all
     * @return list<Address>
     */
    private function recipients(Email $email, array $all): array
    {
        $copied = array_map(fn (Address $a) => $a->getAddress(), [...$email->getCc(), ...$email->getBcc()]);

        return array_values(array_filter($all, fn (Address $a) => ! in_array($a->getAddress(), $copied, true)));
    }

    private function format(Address $address): string
    {
        return $address->toString();
    }

    public function __toString(): string
    {
        return 'resend-api';
    }
}
