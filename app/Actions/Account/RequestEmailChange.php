<?php

namespace App\Actions\Account;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\User;
use App\Notifications\ConfirmEmailChangeNotification;
use App\Support\Actor;
use App\Support\EmailChangeLinks;
use App\Support\MailSetup;
use Closure;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * A person asks to change their own address (WEBU-54): the new one and the current password. The link that takes it
 * over goes to the new address; nothing changes before it is clicked (ConfirmEmailChange). An address another account
 * has gets no mail, and the answer is the same: whether an address is taken shows only to its mailbox.
 */
final class RequestEmailChange
{
    use AsAction;

    /** The keys of the input the action reads (the document names exactly these, K15); the rest is ignored. */
    public const FIELDS = ['email', 'current_password'];

    /**
     * @param  array<string, mixed>  $input  `email`, `current_password`
     *
     * @throws ValidationException
     * @throws Problem 409 `mail_not_configured` when the instance cannot send the link (an org admin changes it)
     */
    public function handle(Actor $actor, array $input): void
    {
        Authorize::check($actor, 'manageSignIn', User::class);
        $user = $actor->user;

        if (! MailSetup::configured()) {
            throw Problem::conflict('mail_not_configured');
        }

        if (is_string($input['email'] ?? null)) {
            $input['email'] = Str::lower(trim($input['email']));
        }

        $valid = Validator::make($input, [
            'current_password' => ['bail', 'required', 'string', function (string $attribute, string $value, Closure $fail) use ($user): void {
                if (! Hash::check($value, (string) $user->password)) {
                    $fail(__('field.current_password.wrong'));
                }
            }],
            'email' => ['required', 'string', 'email', 'max:255', Rule::notIn([$user->email])],
        ], [
            'current_password' => __('field.current_password.wrong'),
            'email.not_in' => __('field.email.same'),
            'email' => __('field.email.invalid'),
        ])->validate();

        if (User::query()->where('email', $valid['email'])->exists()) {
            return;
        }

        Notification::route('mail', $valid['email'])->notify(
            (new ConfirmEmailChangeNotification(EmailChangeLinks::for($user, $valid['email'])))->locale($user->preferredLocale()),
        );
    }
}
