<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class PasswordResetLink extends Notification
{
    public function __construct(private readonly string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Reset your BIOPHLO password')
            ->line('Use this one-time link within 30 minutes.')
            ->action('Reset password', $this->url)
            ->line('If you did not request this, you can ignore this message.');
    }
}
