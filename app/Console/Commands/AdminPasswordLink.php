<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Auth\PasswordLink;
use Illuminate\Console\Command;

/**
 * A fresh set-your-password link for an existing administrator, shown on the console (SECURITY.md
 * §2): for an invitation link that expired, or a forgotten password on a server with no mail.
 * Replaces any earlier link. Audited (auth: password-link). Not for a disabled account.
 */
final class AdminPasswordLink extends Command
{
    protected $signature = 'edqa:admin:link {email : The administrator\'s email address}';

    protected $description = 'Show a one-time link for an administrator to set a new password (no mail needed)';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No administrator with email {$email}.");

            return self::FAILURE;
        }
        if (! $user->is_active) {
            $this->error("{$email} is disabled. A disabled account cannot be given a password link.");

            return self::FAILURE;
        }

        $url = PasswordLink::issueOnConsole($user);

        $this->info("Send this link to {$email} privately (not in a group chat, and not in the same message as the email address):");
        $this->newLine();
        $this->line($url);
        $this->newLine();
        $this->line('It works once and expires after '.PasswordLink::expiryMinutes().' minutes. Any earlier link for this account no longer works. Their current password keeps working until they use it.');

        return self::SUCCESS;
    }
}
