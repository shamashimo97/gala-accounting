<?php

namespace App\Notifications;

use App\Models\Invitation;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class InvitationNotification extends Notification
{
    use Queueable;

    public function __construct(public Invitation $invitation, public string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your invitation to Gala Guests Accounting')
            ->line("You have been invited to Gala Guests Accounting as {$this->invitation->role->label()}.")
            ->action('Accept invitation', route('invitations.accept', $this->token))
            ->line('This link expires on '.$this->invitation->expires_at->timezone(config('gala.timezone'))->format('d M Y H:i').' (Dubai time) and can be used once.')
            ->line('If you were not expecting this invitation, you can ignore this email.');
    }
}
