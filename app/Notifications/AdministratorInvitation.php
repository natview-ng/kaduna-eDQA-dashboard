<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Support\Auth\PasswordLink;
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

        return (new MailMessage)
            ->subject(__('auth.invitation.subject'))
            ->line(__('auth.invitation.intro'))
            ->action(__('auth.invitation.action'), route('password.reset', ['token' => $this->token, 'email' => $email]))
            ->line(__('auth.invitation.expiry', ['minutes' => PasswordLink::expiryMinutes()]))
            ->line(__('auth.invitation.policy'))
            ->line(__('auth.invitation.not_expected'));
    }
}
