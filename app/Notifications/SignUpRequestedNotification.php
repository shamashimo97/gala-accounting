<?php

namespace App\Notifications;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SignUpRequestedNotification extends Notification
{
    use Queueable;

    public function __construct(public User $applicant) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $role = Role::tryFrom((string) $this->applicant->requested_role)?->label() ?? 'a role';

        $mail = (new MailMessage)
            ->subject("Sign-up waiting for approval: {$this->applicant->name}")
            ->line("{$this->applicant->name} ({$this->applicant->email}) signed up to Gala Guests Accounting and asked for {$role} access.");

        if ($this->applicant->signup_note) {
            $mail->line('Their note: '.$this->applicant->signup_note);
        }

        return $mail
            ->action('Review sign-ups', route('users.index'))
            ->line('They cannot sign in until you approve them and pick their role.');
    }
}
