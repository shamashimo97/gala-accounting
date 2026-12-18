<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SignUpApprovedNotification extends Notification
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your Gala Guests Accounting account is approved')
            ->line("Your account has been approved with {$notifiable->role->label()} access.")
            ->action('Sign in', route('login'))
            ->line('Sign in with the email and password you chose when you signed up.');
    }
}
