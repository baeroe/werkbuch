<?php

namespace App\Actions\Users;

use App\Access\Authorize;
use App\Domain\Agents\AgentRole;
use App\Enums\Locale;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\AgentConfig;
use App\Models\User;
use App\Support\AccountInput;
use App\Support\Actor;
use App\Support\ImageInput;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Changes a profile: everybody their own, org admins anybody's. Name, handle, language, time zone and avatar; the
 * e-mail address of a person and the description, responsible person and `wakes_agents` (WEBU-187) of a bot only org
 * admins (bots have no address, people none of the three; the manager keeps `wakes_agents` on, spec Klaus 8.1), a new e-mail address only from the session of the
 * interface (P6: a token could otherwise take an account over through "forgot password"). The rights are checked only
 * for the fields that really change, so a client may send the whole object back: the inherited language and time zone
 * it shows stay inherited (A391). Only the fields the input names change; a bot keeps a responsible person (`null` is
 * refused, as CreateBot never leaves one out). The event `user.updated` lists what really changed, and nothing changed
 * means no event and no write.
 */
final class UpdateUser
{
    use AsAction;

    /** The keys of the input the action reads (the document names exactly these, K15); the rest is ignored. */
    public const FIELDS = ['name', 'handle', 'email', 'locale', 'timezone', 'avatar_url', 'description', 'owner_id', 'wakes_agents'];

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws Problem 403 `session_required` for a new e-mail address through a token (P6)
     */
    public function handle(Actor $actor, User $user, array $input): User
    {
        Authorize::check($actor, 'update', $user);

        foreach (['name', 'description', 'email'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = trim($input[$field]);
            }
        }

        $input = AccountInput::normalize($input);

        if (is_string($input['email'] ?? null)) {
            $input['email'] = Str::lower($input['email']);
        }

        // what UserResource shows is the effective language and time zone: the inherited one coming back is no
        // setting of the account's own (A391), so it keeps following the organization
        if (array_key_exists('locale', $input) && $user->locale === null && $input['locale'] === $user->effectiveLocale()->value) {
            unset($input['locale']);
        }

        if (array_key_exists('timezone', $input) && $user->timezone === null && $input['timezone'] === $user->effectiveTimezone()) {
            unset($input['timezone']);
        }

        // the responsible person the bot has, coming back unchanged, is no new choice (A75, as `bot_id` of a webhook): a
        // person deactivated since does not refuse the bot's own answer, a new one still has to be an active person
        if ($user->isBot() && array_key_exists('owner_id', $input) && $user->owner_id !== null && $input['owner_id'] === $user->owner_id) {
            unset($input['owner_id']);
        }

        $current = [
            'name' => $user->name,
            'handle' => $user->handle,
            'email' => $user->email,
            'locale' => $user->locale?->value,
            'timezone' => $user->timezone,
            'description' => $user->description,
            'owner_id' => $user->owner_id,
            'wakes_agents' => (bool) $user->wakes_agents, // a new row has the default of the column only once read again
        ];

        $changing = fn (string $field): bool => array_key_exists($field, $input) && $input[$field] !== $current[$field];

        if ($user->isPerson() && $changing('email')) {
            Authorize::check($actor, 'changeEmail', $user);

            if ($actor->token !== null) {
                throw Problem::forbidden(__('problem.reason.session_required'), 'session_required');
            }
        }

        if ($user->isBot() && ($changing('description') || $changing('owner_id') || $changing('wakes_agents'))) {
            Authorize::check($actor, 'configureBot', $user);
        }

        $avatar = ImageInput::url($user, 'avatar');

        $valid = Validator::make($input, [
            'name' => ['sometimes', 'required', 'string', 'max:'.AccountInput::NAME_MAX],
            'handle' => ['sometimes', ...AccountInput::handle($user)],
            'email' => $user->isBot()
                ? ['prohibited']
                : ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'locale' => ['sometimes', 'required', Rule::in(Locale::values())],
            'timezone' => ['sometimes', 'required', 'string', 'timezone:all'],
            'avatar_url' => ['sometimes', ...ImageInput::rules($avatar)],
            'description' => $user->isBot() ? ['sometimes', 'nullable', 'string', 'max:'.AccountInput::DESCRIPTION_MAX] : ['prohibited'],
            // a bot keeps a responsible person, as CreateBot gives it one: not named stays, `null` is refused (only the
            // default bot has none, and its own answer may come back)
            'owner_id' => $user->isBot()
                ? ['sometimes', 'bail', $user->owner_id === null ? 'nullable' : 'required', 'string', 'ulid', AccountInput::owner()]
                : ['prohibited'],
            'wakes_agents' => $user->isBot() ? ['sometimes', 'required', 'boolean'] : ['prohibited'],
        ], [...AccountInput::messages(), ...ImageInput::messages('avatar_url')])->validate();

        if (array_key_exists('wakes_agents', $valid)) {
            $valid['wakes_agents'] = (bool) $valid['wakes_agents'];
            if (! $valid['wakes_agents'] && AgentConfig::query()->where('bot_id', $user->id)->where('role', AgentRole::Manager->value)->exists()) {
                throw ValidationException::withMessages(['wakes_agents' => __('field.wakes_agents.manager')]);
            }
        }

        $changes = [];

        foreach ($current as $field => $old) {
            if (array_key_exists($field, $valid) && $valid[$field] !== $old) {
                $changes[$field] = ['old' => $old, 'new' => $valid[$field]];
            }
        }

        DB::transaction(function () use ($actor, $user, $valid, $avatar, $changes): void {
            if (array_key_exists('avatar_url', $valid)) {
                $changes += array_filter(['avatar_url' => ImageInput::apply($user, 'avatar', $valid['avatar_url'], $avatar)]);
            }

            if ($changes === []) {
                return;
            }

            $user->update(array_map(fn (array $change) => $change['new'], array_diff_key($changes, ['avatar_url' => true])));
            EventRecorder::record(EventType::UserUpdated, $actor, $user, null, $changes);
        });

        return $user;
    }
}
