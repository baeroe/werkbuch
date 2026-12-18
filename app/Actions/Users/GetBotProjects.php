<?php

namespace App\Actions\Users;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\User;
use App\Support\Actor;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The projects of a bot as they are kept at the bot (org admins, WEBU-273): every project or a selection, and the role
 * the bot gets there. A person is no bot: 404.
 */
final class GetBotProjects
{
    use AsAction;

    /**
     * @throws Problem 403, 404
     */
    public function handle(Actor $actor, User $bot): User
    {
        Authorize::check($actor, 'manageBotProjects', $bot);

        if (! $bot->isBot()) {
            throw Problem::notFound();
        }

        return $bot;
    }
}
