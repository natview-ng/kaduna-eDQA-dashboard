<?php

declare(strict_types=1);

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Password;

/**
 * A one-time set-your-password link for an administrator, from the Fortify password broker
 * (SECURITY.md §2): the same link as "Forgot your password?", so the policy, history, expiry and
 * throttle all apply. Issuing one replaces any earlier link for that account.
 */
final class PasswordLink
{
    /** A fresh token for the account, for an email (the invitation) or to show on the console. */
    public static function token(User $user): string
    {
        return Password::broker(self::broker())->createToken($user);
    }

    public static function url(User $user, string $token): string
    {
        return route('password.reset', ['token' => $token, 'email' => $user->email]);
    }

    /**
     * Issues a link to show on the console (`edqa:admin:create --link`, `edqa:admin:link`), for a
     * server with no mail. Audited (auth: password-link), never with the token.
     */
    public static function issueOnConsole(User $user): string
    {
        $url = self::url($user, self::token($user));
        AuthAudit::record('password-link', $user, ['expires_in_minutes' => self::expiryMinutes()], byUser: false, context: ['source' => 'console']);

        return $url;
    }

    public static function expiryMinutes(): int
    {
        return (int) config('auth.passwords.'.self::broker().'.expire');
    }

    private static function broker(): string
    {
        return (string) config('fortify.passwords');
    }
}
