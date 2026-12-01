<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\AdministratorInvitation;
use App\Support\Auth\PasswordLink;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

use Throwable;

/**
 * The only way to create an administrator (SECURITY.md §2): no registration, no user-management
 * page. The account is verified and active, and signs in with its password (no MFA, D-84). The
 * password policy applies (SECURITY.md §2, Password::defaults). Audited through the
 * User model (source = console).
 *
 * With --invite, nobody types the password: the account gets a random one no one knows, and the
 * person is emailed a password-reset link to choose their own. The account and the email go
 * together: if the email cannot be sent, nothing is created.
 *
 * With --link, the same one-time link is shown on the console instead, for a server with no mail:
 * the operator passes it on privately and still never knows the password. If it expires,
 * `edqa:admin:link` issues a new one.
 */
final class CreateAdmin extends Command
{
    /** SECURITY.md §2: keep to three or fewer for v1; above that, revisit roles (Q-08). */
    private const RECOMMENDED_MAXIMUM = 3;

    protected $signature = 'edqa:admin:create
        {--invite : Email the person a link to set their own password instead of typing one here}
        {--link : Show that link here instead of emailing it, to pass on privately (no mail needed)}';

    protected $description = 'Create an administrator account (interactive)';

    public function handle(): int
    {
        $invite = (bool) $this->option('invite');
        $link = (bool) $this->option('link');
        if ($invite && $link) {
            $this->error('Choose --invite (email the link) or --link (show it here), not both.');

            return self::FAILURE;
        }
        $setByPerson = $invite || $link;

        $input = [
            'name' => text('Name', required: true),
            'email' => text('Email', required: true),
        ];
        if (! $setByPerson) {
            $input['password'] = password('Password', required: true);
            $input['password_confirmation'] = password('Confirm password', required: true);
        }

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            ...($setByPerson ? [] : ['password' => ['required', 'confirmed', Password::defaults()]]),
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $url = null;
        try {
            $user = DB::transaction(function () use ($input, $invite, $link, &$url): User {
                $user = new User;
                $user->forceFill([
                    'name' => $input['name'],
                    'email' => $input['email'],
                    'password' => $input['password'] ?? Str::password(64),
                    'email_verified_at' => now(),
                ])->save();

                if ($invite) {
                    $user->notify(new AdministratorInvitation(PasswordLink::token($user)));
                }
                if ($link) {
                    $url = PasswordLink::issueOnConsole($user);
                }

                return $user;
            });
        } catch (Throwable $e) {
            $this->error(($invite ? 'The invitation email could not be sent, so no account was created' : 'The account could not be created')
                .": {$e->getMessage()}");

            return self::FAILURE;
        }

        if ($url !== null) {
            $this->info("Administrator {$user->email} created. Send them this link privately (not in a group chat, and not in the same message as the email address):");
            $this->newLine();
            $this->line($url);
            $this->newLine();
            $this->line('It works once and expires after '.PasswordLink::expiryMinutes()." minutes. They choose their password there, then sign in at /login. If it expires, run: php artisan edqa:admin:link {$user->email}");
        } else {
            $this->info($invite
                ? "Administrator {$user->email} created. They have been emailed a link to set their password, then sign in at /login."
                : "Administrator {$user->email} created. They can sign in at /login.");
        }

        $active = User::query()->where('is_active', true)->count();
        if ($active > self::RECOMMENDED_MAXIMUM) {
            $this->warn("There are now {$active} active administrators. SECURITY.md §2 recommends ".self::RECOMMENDED_MAXIMUM.' or fewer for v1; above that, revisit roles before launch (open question Q-08).');
        }

        return self::SUCCESS;
    }
}
