<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\URL;

/**
 * The link that confirms a new address of the own account (WEBU-54): the relative signed URL of the route
 * `email.confirm` behind APP_URL, valid for an hour. No row is stored: the stamp binds the link to the account, its
 * address and its password as they are now, so taking the address over (or a new password) ends every link made before.
 */
final class EmailChangeLinks
{
    public const VALID_MINUTES = 60;

    public static function for(User $user, string $email): string
    {
        return rtrim((string) config('app.url'), '/').URL::temporarySignedRoute(
            'email.confirm',
            now()->addMinutes(self::VALID_MINUTES),
            ['email' => $email, 'stamp' => self::stamp($user)],
            absolute: false,
        );
    }

    public static function stamp(User $user): string
    {
        return hash_hmac('sha256', $user->id.'|'.$user->email.'|'.$user->password, (string) config('app.key'));
    }
}
