<?php

namespace App\Actions\Account;

use App\Access\Authorize;
use App\Actions\Auth\EndSessions;
use App\Auth\KnownDevice;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Models\User;
use App\Notifications\EmailChangedNotification;
use App\Support\Actor;
use App\Support\EmailChangeLinks;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Takes over the address a person confirmed with the link of RequestEmailChange (WEBU-54), in the session of that
 * person. The stamp has to match the account as it is now, so the link works once. The other sessions end and the open
 * links of "forgot password" (made for the old address) go (Ruling WEBU-54); the old address learns of the change.
 */
final class ConfirmEmailChange
{
    use AsAction;

    /**
     * @throws ValidationException at `email` when the link is not (any more) the account's or the address is taken by now
     */
    public function handle(Actor $actor, string $email, string $stamp): void
    {
        Authorize::check($actor, 'manageSignIn', User::class);
        $user = $actor->user;

        if (! hash_equals(EmailChangeLinks::stamp($user), $stamp)) {
            throw ValidationException::withMessages(['email' => __('email_change.invalid')]);
        }

        Validator::make(['email' => $email], ['email' => [Rule::unique('users', 'email')]], ['email.unique' => __('field.email.taken')])->validate();

        $old = (string) $user->email;

        DB::transaction(function () use ($actor, $user, $email, $old): void {
            /** @var PasswordBroker $broker */
            $broker = Password::broker(config('fortify.passwords'));
            $broker->deleteToken($user);

            // a new remember token signs out the browsers its cookie keeps signed in, as SetPassword does
            $user->forceFill(['email' => $email, 'remember_token' => Str::random(60)])->save();
            EndSessions::run($user, session()->getId());
            EventRecorder::record(EventType::UserUpdated, $actor, $user, null, ['email' => ['old' => $old, 'new' => $email]]);
            // the known device is bound to the address: this browser stays one
            DB::afterCommit(fn () => KnownDevice::renew($user));
        });

        Notification::route('mail', $old)->notify((new EmailChangedNotification($email))->locale($user->preferredLocale()));
    }
}
