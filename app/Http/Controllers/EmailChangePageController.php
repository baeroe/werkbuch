<?php

namespace App\Http\Controllers;

use App\Actions\Account\ConfirmEmailChange;
use App\Support\Actor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The link of the mail that confirms a new own address (WEBU-54), opened in a session of the account (`auth`): a link
 * scanner of the mailbox has none and changes nothing. Every outcome lands on Settings → Security with its sentence.
 */
final class EmailChangePageController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $back = redirect('/me/security');

        if (! $request->hasValidSignature(absolute: false)) {
            return $back->with('error', __('email_change.invalid'));
        }

        try {
            ConfirmEmailChange::run(Actor::fromRequest($request), (string) $request->query('email'), (string) $request->query('stamp'));
        } catch (ValidationException $refused) {
            return $back->with('error', $refused->getMessage());
        }

        return $back->with('status', __('email_change.done', ['email' => $request->query('email')]));
    }
}
