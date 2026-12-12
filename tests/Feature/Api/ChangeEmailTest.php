<?php

use App\Events\EventType;
use App\Models\User;
use App\Notifications\ConfirmEmailChangeNotification;
use App\Notifications\EmailChangedNotification;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;

/*
 * Changing the own address (WEBU-54): the new one and the current password ask for a link, which goes to the new
 * address; the address changes only when the link is opened in a session of the account. The old address hears of it.
 */

beforeEach(function () {
    config(['mail.default' => 'smtp']);
    Notification::fake();
});

/** The link of the one mail sent to `$to`. */
$linkTo = function (string $to): string {
    $sent = null;
    Notification::assertSentOnDemand(ConfirmEmailChangeNotification::class, function (ConfirmEmailChangeNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($to, &$sent): bool {
        $sent = $notification->toMail($notifiable)->actionUrl;

        return $notifiable->routes['mail'] === $to;
    });

    return (string) $sent;
};

it('sends the link to the new address, trimmed and small, and changes nothing yet', function () use ($linkTo) {
    $lene = User::factory()->create(['email' => 'lene@example.com', 'password' => 'secret-password']);

    $this->actingAs($lene)->postJson('/api/v1/me/email', ['email' => '  Lene.Neu@Example.com ', 'current_password' => 'secret-password'])
        ->assertNoContent();

    expect($lene->fresh()?->email)->toBe('lene@example.com')
        ->and($linkTo('lene.neu@example.com'))->toStartWith(config('app.url').'/email/confirm?')
        ->and(eventsOf(EventType::UserUpdated, $lene))->toBeEmpty();
});

it('names a wrong password, an invalid or the own address at its field', function (array $input, string $field, string $message) {
    speakGerman();
    $lene = User::factory()->create(['email' => 'lene@example.com', 'password' => 'secret-password']);

    $this->actingAs($lene)->postJson('/api/v1/me/email', $input + ['email' => 'neu@example.com', 'current_password' => 'secret-password'])
        ->assertUnprocessable()->assertJsonPath("errors.{$field}", [$message]);

    Notification::assertNothingSent();
})->with([
    'wrong password' => [['current_password' => 'nope'], 'current_password', 'Das aktuelle Passwort stimmt nicht.'],
    'no password' => [['current_password' => null], 'current_password', 'Das aktuelle Passwort stimmt nicht.'],
    'no address' => [['email' => ''], 'email', 'Das ist keine gültige E-Mail-Adresse.'],
    'not an address' => [['email' => 'lene'], 'email', 'Das ist keine gültige E-Mail-Adresse.'],
    'the own one' => [['email' => ' LENE@example.com'], 'email', 'Das ist schon deine Adresse.'],
]);

it('answers the same for an address another account has and sends nothing', function () {
    User::factory()->create(['email' => 'taken@example.com']);
    $lene = User::factory()->create(['password' => 'secret-password']);

    $this->actingAs($lene)->postJson('/api/v1/me/email', ['email' => 'taken@example.com', 'current_password' => 'secret-password'])
        ->assertNoContent();

    Notification::assertNothingSent();
});

it('refuses without a mail server', function () {
    config(['mail.default' => 'log']);

    $this->actingAs(User::factory()->create(['password' => 'secret-password']))
        ->postJson('/api/v1/me/email', ['email' => 'neu@example.com', 'current_password' => 'secret-password'])
        ->assertConflict()->assertJsonPath('reason', 'mail_not_configured');
});

it('shares the limit of tries with the password and names it at the current password', function () {
    $lene = User::factory()->create(['password' => 'secret-password']);

    foreach (range(1, 6) as $try) {
        $this->actingAs($lene)->putJson('/api/v1/me/password', ['current_password' => 'nope'])->assertUnprocessable();
    }

    $this->actingAs($lene)->postJson('/api/v1/me/email', ['email' => 'neu@example.com', 'current_password' => 'secret-password'])
        ->assertTooManyRequests()->assertJsonPath('errors.current_password.0', fn (string $message) => $message !== '');
});

it('takes the address over with the link, ends the other sessions and tells the old address', function () use ($linkTo) {
    config(['session.driver' => 'database']);
    $lene = User::factory()->create(['email' => 'lene@example.com', 'password' => 'secret-password']);
    Password::broker(config('fortify.passwords'))->createToken($lene);
    DB::table('sessions')->insert(['id' => 'elsewhere', 'user_id' => $lene->id, 'payload' => '', 'last_activity' => time()]);
    $login = $this->post('/login', ['email' => 'lene@example.com', 'password' => 'secret-password']);
    $session = (string) $login->getCookie(config('session.cookie'))?->getValue();
    Auth::forgetGuards();
    $this->withCookie(config('session.cookie'), $session)->withCredentials()->withHeader('Referer', config('app.url'))
        ->postJson('/api/v1/me/email', ['email' => 'lene.neu@example.com', 'current_password' => 'secret-password'])->assertNoContent();
    // the API call left the guard of Sanctum as the default one
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $remember = (string) $lene->fresh()?->remember_token;

    $this->withCookie(config('session.cookie'), $session)->get($linkTo('lene.neu@example.com'))
        ->assertRedirect('/me/security')->assertSessionHas('status', __('email_change.done', ['email' => 'lene.neu@example.com']));

    $event = eventsOf(EventType::UserUpdated, $lene)->sole();
    expect($lene->fresh()?->email)->toBe('lene.neu@example.com')
        ->and([$event->actor_id, $event->changes])->toBe([$lene->id, ['email' => ['old' => 'lene@example.com', 'new' => 'lene.neu@example.com']]])
        ->and(DB::table('sessions')->where('user_id', $lene->id)->pluck('id')->all())->toBe([$session])
        // a browser kept signed in by its remember cookie is signed out as well
        ->and($lene->fresh()?->remember_token)->not->toBeIn(['', $remember])
        ->and(DB::table('password_reset_tokens')->count())->toBe(0);
    Notification::assertSentOnDemand(EmailChangedNotification::class, function (EmailChangedNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool {
        return $notifiable->routes['mail'] === 'lene@example.com'
            && in_array(__('mail.email_changed.intro', ['email' => 'lene.neu@example.com']), $notification->toMail($notifiable)->introLines, true);
    });
});

it('refuses a link that is used, expired, forged or another account\'s', function (string $case) use ($linkTo) {
    $lene = User::factory()->create(['email' => 'lene@example.com', 'password' => 'secret-password']);
    $this->actingAs($lene)->postJson('/api/v1/me/email', ['email' => 'lene.neu@example.com', 'current_password' => 'secret-password']);
    $link = $linkTo('lene.neu@example.com');
    $visitor = $lene;

    match ($case) {
        'used' => $lene->forceFill(['email' => 'lene.zwei@example.com'])->save(),
        'password changed' => $lene->forceFill(['password' => 'other-password'])->save(),
        'expired' => $this->travel(61)->minutes(),
        'forged' => $link = str_replace('lene.neu', 'mallory', $link),
        'another account' => $visitor = User::factory()->create(),
    };

    Auth::shouldUse('web');
    $this->actingAs($visitor)->get($link)->assertRedirect('/me/security')->assertSessionHas('error', __('email_change.invalid'));

    expect(User::query()->where('email', 'lene.neu@example.com')->exists())->toBeFalse();
    Notification::assertSentOnDemandTimes(EmailChangedNotification::class, 0);
})->with(['used', 'password changed', 'expired', 'forged', 'another account']);

it('refuses an expired link whose expiry PHP did not parse', function () use ($linkTo) {
    $lene = User::factory()->create(['email' => 'lene@example.com', 'password' => 'secret-password']);
    $this->actingAs($lene)->postJson('/api/v1/me/email', ['email' => 'lene.neu@example.com', 'current_password' => 'secret-password']);
    $link = $linkTo('lene.neu@example.com');
    $this->travel(61)->minutes();
    Auth::shouldUse('web');
    $this->actingAs($lene);

    // GHSA-v5ch-g375-82r6: `signature=` pairs padded in past max_input_vars keep the raw query signed, but PHP parses no `expires`
    $request = Request::create($link);
    $request->query->remove('expires');
    $response = TestResponse::fromBaseResponse(app(HttpKernel::class)->handle($request));

    $response->assertRedirect('/me/security')->assertSessionHas('error', __('email_change.invalid'));
    expect($lene->fresh()?->email)->toBe('lene@example.com');
});

it('refuses an address taken since the link was sent', function () use ($linkTo) {
    $lene = User::factory()->create(['email' => 'lene@example.com', 'password' => 'secret-password']);
    $this->actingAs($lene)->postJson('/api/v1/me/email', ['email' => 'lene.neu@example.com', 'current_password' => 'secret-password']);
    User::factory()->create(['email' => 'lene.neu@example.com']);
    Auth::shouldUse('web');

    $this->actingAs($lene)->get($linkTo('lene.neu@example.com'))
        ->assertRedirect('/me/security')->assertSessionHas('error', __('field.email.taken'));

    expect($lene->fresh()?->email)->toBe('lene@example.com');
});

it('asks a guest to sign in first', function () use ($linkTo) {
    $lene = User::factory()->create(['password' => 'secret-password']);
    $this->actingAs($lene)->postJson('/api/v1/me/email', ['email' => 'lene.neu@example.com', 'current_password' => 'secret-password']);
    Auth::shouldUse('web');
    Auth::logout();

    $this->get($linkTo('lene.neu@example.com'))->assertRedirect('/login');
});

it('writes the mail with the link and how long it lives', function () {
    speakGerman();
    $mail = (new ConfirmEmailChangeNotification('https://pm.example.com/email/confirm?x'))->toMail(Notification::route('mail', 'neu@example.com'));

    expect([$mail->subject, $mail->actionUrl, $mail->outroLines[0]])
        ->toBe(['Bestätige deine neue Adresse', 'https://pm.example.com/email/confirm?x', 'Der Link gilt 60 Minuten und nur, wenn du in werkbuch angemeldet bist.']);
});
