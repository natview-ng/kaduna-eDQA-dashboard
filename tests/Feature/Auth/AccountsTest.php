<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\AdministratorInvitation;
use App\Support\Config\EnvFlag;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Spatie\Activitylog\Models\Activity;

// ---- edqa:admin:create (SECURITY.md §2: accounts by artisan command only)

it('creates a verified, active administrator interactively', function (): void {
    $this->artisan('edqa:admin:create')
        ->expectsQuestion('Name', 'Amina Bello')
        ->expectsQuestion('Email', 'amina@example.test')
        ->expectsQuestion('Password', 'Correct-Horse-12')
        ->expectsQuestion('Confirm password', 'Correct-Horse-12')
        ->expectsOutputToContain('amina@example.test')
        ->assertSuccessful();

    $user = User::query()->where('email', 'amina@example.test')->sole();
    expect($user->name)->toBe('Amina Bello')
        ->and($user->is_active)->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check('Correct-Horse-12', $user->password))->toBeTrue();

    $entry = Activity::query()->forSubject($user)->where('event', 'created')->sole();
    expect($entry->properties['attributes'])->toMatchArray(['email' => 'amina@example.test'])
        ->and($entry->properties['source'])->toBe('console');
});

it('rejects a weak password and a duplicate email', function (): void {
    User::factory()->create(['email' => 'taken@example.test']);

    $this->artisan('edqa:admin:create')
        ->expectsQuestion('Name', 'X')
        ->expectsQuestion('Email', 'taken@example.test')
        ->expectsQuestion('Password', 'short')
        ->expectsQuestion('Confirm password', 'short')
        ->assertFailed();

    expect(User::query()->where('email', 'taken@example.test')->count())->toBe(1);
});

it('warns when more than three administrators are active', function (): void {
    User::factory()->count(3)->create();

    $this->artisan('edqa:admin:create')
        ->expectsQuestion('Name', 'Fourth Admin')
        ->expectsQuestion('Email', 'fourth@example.test')
        ->expectsQuestion('Password', 'Correct-Horse-12')
        ->expectsQuestion('Confirm password', 'Correct-Horse-12')
        ->expectsOutputToContain('4 active administrators')
        ->assertSuccessful();
});

// ---- edqa:admin:create --invite: the person sets their own password from an emailed link

it('invites an administrator by email without anyone typing their password', function (): void {
    Notification::fake();

    $this->artisan('edqa:admin:create', ['--invite' => true])
        ->expectsQuestion('Name', 'Amina Bello')
        ->expectsQuestion('Email', 'amina@example.test')
        ->expectsOutputToContain('amina@example.test')
        ->assertSuccessful();

    $user = User::query()->where('email', 'amina@example.test')->sole();
    expect($user->is_active)->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull();

    $token = null;
    Notification::assertSentTo($user, AdministratorInvitation::class, function (AdministratorInvitation $n) use ($user, &$token): bool {
        $token = $n->token;
        $mail = $n->toMail($user);

        return str_contains((string) $mail->actionUrl, '/reset-password/')
            && str_contains((string) $mail->actionUrl, urlencode('amina@example.test'));
    });
    expect(Password::broker()->tokenExists($user, (string) $token))->toBeTrue();

    $entry = Activity::query()->forSubject($user)->where('event', 'created')->sole();
    expect($entry->properties['source'])->toBe('console');
});

it('lets the invited administrator set a password from the link and sign in with it', function (): void {
    Notification::fake();

    $this->artisan('edqa:admin:create', ['--invite' => true])
        ->expectsQuestion('Name', 'Amina Bello')
        ->expectsQuestion('Email', 'amina@example.test')
        ->assertSuccessful();

    $user = User::query()->where('email', 'amina@example.test')->sole();
    $token = null;
    Notification::assertSentTo($user, AdministratorInvitation::class, function (AdministratorInvitation $n) use (&$token): bool {
        $token = $n->token;

        return true;
    });

    $this->post(route('password.update'), [
        'token' => $token,
        'email' => 'amina@example.test',
        'password' => 'Correct-Horse-12',
        'password_confirmation' => 'Correct-Horse-12',
    ])->assertSessionHasNoErrors();

    expect(Hash::check('Correct-Horse-12', $user->refresh()->password))->toBeTrue();
});

it('sends no invitation for a duplicate email', function (): void {
    Notification::fake();
    User::factory()->create(['email' => 'taken@example.test']);

    $this->artisan('edqa:admin:create', ['--invite' => true])
        ->expectsQuestion('Name', 'X')
        ->expectsQuestion('Email', 'taken@example.test')
        ->assertFailed();

    Notification::assertNothingSent();
    expect(User::query()->where('email', 'taken@example.test')->count())->toBe(1);
});

it('creates no account when the invitation email cannot be sent', function (): void {
    $this->mock(NotificationDispatcher::class, function ($mock): void {
        $mock->shouldReceive('send')->andThrow(new RuntimeException('mail server unreachable'));
    });

    $this->artisan('edqa:admin:create', ['--invite' => true])
        ->expectsQuestion('Name', 'Amina Bello')
        ->expectsQuestion('Email', 'amina@example.test')
        ->expectsOutputToContain('mail server unreachable')
        ->assertFailed();

    expect(User::query()->where('email', 'amina@example.test')->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->count())->toBe(0);
});

// ---- edqa:admin:create --link: the same set-your-password link, shown instead of emailed

it('shows a working set-your-password link instead of emailing it', function (): void {
    Notification::fake();

    // The link starts with APP_URL: on the server, the address people actually use.
    $this->artisan('edqa:admin:create', ['--link' => true])
        ->expectsQuestion('Name', 'Amina Bello')
        ->expectsQuestion('Email', 'amina@example.test')
        ->expectsOutputToContain(rtrim((string) config('app.url'), '/').'/reset-password/')
        ->expectsOutputToContain('60 minutes')
        ->assertSuccessful();

    Notification::assertNothingSent();
    $user = User::query()->where('email', 'amina@example.test')->sole();
    expect($user->is_active)->toBeTrue()
        ->and(DB::table('password_reset_tokens')->where('email', 'amina@example.test')->count())->toBe(1);
});

it('puts the person\'s email in the shown link', function (): void {
    $this->artisan('edqa:admin:create', ['--link' => true])
        ->expectsQuestion('Name', 'Amina Bello')
        ->expectsQuestion('Email', 'amina@example.test')
        ->expectsOutputToContain('email='.urlencode('amina@example.test'))
        ->assertSuccessful();
});

it('refuses --invite and --link together', function (): void {
    Notification::fake();

    $this->artisan('edqa:admin:create', ['--invite' => true, '--link' => true])->assertFailed();

    Notification::assertNothingSent();
    expect(User::query()->count())->toBe(0);
});

it('records that a set-your-password link was issued with --link', function (): void {
    $this->artisan('edqa:admin:create', ['--link' => true])
        ->expectsQuestion('Name', 'Amina Bello')
        ->expectsQuestion('Email', 'amina@example.test')
        ->assertSuccessful();

    $user = User::query()->where('email', 'amina@example.test')->sole();
    $entry = Activity::query()->forSubject($user)->where('event', 'password-link')->sole();
    expect($entry->causer_id)->toBeNull()
        ->and($entry->properties['source'])->toBe('console');
});

// ---- edqa:admin:link: a fresh link for an existing account (expired link, forgotten password, no mail)

/** Runs edqa:admin:link and returns the link it printed. */
function issuedLink(string $email): string
{
    expect(Artisan::call('edqa:admin:link', ['email' => $email]))->toBe(0);
    preg_match('#https?://\S+/reset-password/\S+#', Artisan::output(), $m);

    return $m[0] ?? '';
}

it('issues a link that sets the password of an existing administrator, and records it', function (): void {
    $user = User::factory()->create(['email' => 'amina@example.test']);

    $url = issuedLink('amina@example.test');
    expect($url)->toContain('email='.urlencode('amina@example.test'));

    $this->get($url)->assertOk();
    $token = basename((string) parse_url($url, PHP_URL_PATH));
    $this->post(route('password.update'), [
        'token' => $token,
        'email' => 'amina@example.test',
        'password' => 'Correct-Horse-12',
        'password_confirmation' => 'Correct-Horse-12',
    ])->assertSessionHasNoErrors();

    expect(Hash::check('Correct-Horse-12', $user->refresh()->password))->toBeTrue()
        ->and(Activity::query()->forSubject($user)->where('event', 'password-link')->count())->toBe(1);
});

it('makes an earlier link stop working when a new one is issued', function (): void {
    $user = User::factory()->create(['email' => 'amina@example.test']);

    $first = basename((string) parse_url(issuedLink('amina@example.test'), PHP_URL_PATH));
    issuedLink('amina@example.test');

    expect(Password::broker()->tokenExists($user, $first))->toBeFalse();
});

it('issues no link for an unknown or disabled account', function (): void {
    User::factory()->create(['email' => 'leaver@example.test', 'is_active' => false]);

    $this->artisan('edqa:admin:link', ['email' => 'nobody@example.test'])->assertFailed();
    $this->artisan('edqa:admin:link', ['email' => 'leaver@example.test'])->assertFailed();

    expect(DB::table('password_reset_tokens')->count())->toBe(0);
});

// ---- edqa:admin:disable

it('disables an administrator, ends their sessions and records it', function (): void {
    $user = User::factory()->create(['email' => 'leaver@example.test']);
    DB::table('sessions')->insert(['id' => 'sess-1', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

    $this->artisan('edqa:admin:disable', ['email' => 'leaver@example.test'])->assertSuccessful();

    expect($user->refresh()->is_active)->toBeFalse()
        ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(0)
        ->and(Activity::query()->forSubject($user)->where('event', 'updated')->sole()->properties['attributes'])
        ->toBe(['is_active' => false]);
});

it('fails for an unknown email', function (): void {
    $this->artisan('edqa:admin:disable', ['email' => 'nobody@example.test'])->assertFailed();
});

it('refuses to log a disabled administrator in', function (): void {
    $user = User::factory()->create(['is_active' => false]);

    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();
});

// ---- Password policy and session cookie (SECURITY.md §2)

// The password policy itself is in PasswordPolicyTest.

it('issues a Secure, HttpOnly, SameSite=Lax session cookie, encrypted, for 2 hours idle', function (): void {
    expect(config('session.encrypt'))->toBeTrue()
        ->and(config('session.lifetime'))->toBe(120);

    config(['session.secure' => true]);
    $cookie = collect($this->get(route('login'))->headers->getCookies())
        ->first(fn ($c): bool => $c->getName() === config('session.cookie'));

    expect($cookie)->not->toBeNull()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax');
});

it('makes the session cookie Secure unless SESSION_SECURE_COOKIE=false', function (string $value, bool $secure): void {
    expect(EnvFlag::enabledUnlessFalse($value))->toBe($secure);
})->with([
    'unset' => ['', true],
    'true' => ['true', true],
    'false (local http only)' => ['false', false],
]);
