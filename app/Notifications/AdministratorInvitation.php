<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "You have an administrator account: set your password" (SECURITY.md §2), sent by
 * `edqa:admin:create --invite`. The link is an ordinary password-reset link from the Fortify
 * broker, so the password policy, history, expiry and throttle all apply unchanged. Sent
 * synchronously, inside the command's transaction: if the email cannot go, no account is created.
 */
final class AdministratorInvitation extends Notification
{
    public function __construct(
        public readonly string $token,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $email = $notifiable->routeNotificationFor('mail');
        $broker = (string) config('fortify.passwords');
        $minutes = (int) config("auth.passwords.{$broker}.expire");

        return (new MailMessage)
            ->subject(__('auth.invitation.subject'))
            ->line(__('auth.invitation.intro'))
            ->action(__('auth.invitation.action'), route('password.reset', ['token' => $this->token, 'email' => $email]))
            ->line(__('auth.invitation.expiry', ['minutes' => $minutes]))
            ->line(__('auth.invitation.policy'))
            ->line(__('auth.invitation.not_expected'));
    }
}
