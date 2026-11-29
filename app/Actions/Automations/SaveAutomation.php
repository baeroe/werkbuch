<?php

namespace App\Actions\Automations;

use App\Access\Authorize;
use App\Domain\Automations\AutomationKey;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Automation;
use App\Models\Organization;
use App\Support\Actor;
use App\Support\Automations;
use App\Support\CatalogLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Switches an automation of the organisation on or off and sets its settings (spec 4.13, WEBU-73: one setting for every
 * project; org admins, `org.manage`). `enabled` is required (a value of Laravel's `boolean`); `settings` is an object of
 * which only the keys of the automation count (`days` 1–3650 for the nightly ones), a key not sent keeps what is stored.
 * Runs under the catalog lock (the organisation row); writes the row by its key and records `automation.updated`
 * without a project, with `{enabled, days}` as far as they change. Nothing changed writes nothing.
 */
final class SaveAutomation
{
    use AsAction;

    /** The keys of the input the action reads (the OpenAPI document holds its body against them). */
    public const FIELDS = ['enabled', 'settings'];

    /**
     * @param  array<array-key, mixed>  $input  `enabled`, `settings`
     *
     * @throws Problem 404 for an unknown key, 403 for anyone but org admins
     * @throws ValidationException at `enabled`, `settings`, `settings.days`
     */
    public function handle(Actor $actor, string $key, array $input): Automation
    {
        $key = AutomationKey::tryFrom($key) ?? throw Problem::notFound();
        Authorize::check($actor, 'manageAutomations', Organization::class);

        $errors = [];
        $enabled = self::enabled($input, $errors);
        $sent = self::settings($input, $key, $errors);

        if ($errors !== [] || $enabled === null) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($actor, $key, $enabled, $sent): Automation {
            CatalogLock::take();

            $current = Automation::query()->where('key', $key)->lockForUpdate()->first() ?? Automations::unsaved($key);
            $before = self::normal($key, $current->settings);
            $after = [...$before, ...$sent];

            $changes = [];

            if ($current->enabled !== $enabled) {
                $changes['enabled'] = ['old' => $current->enabled, 'new' => $enabled];
            }

            foreach ($after as $name => $value) {
                if ($before[$name] !== $value) {
                    $changes[$name] = ['old' => $before[$name], 'new' => $value];
                }
            }

            if ($changes === []) {
                return $current;
            }

            if ($current->exists) {
                $current->update(['enabled' => $enabled, 'settings' => $after]);
                $saved = $current;
            } else {
                $saved = Automation::query()->create(['key' => $key, 'enabled' => $enabled, 'settings' => $after]);
                // a PUT switches an automation that always exists: 200, never 201
                $saved->wasRecentlyCreated = false;
            }

            EventRecorder::record(EventType::AutomationUpdated, $actor, $saved, null, $changes);

            return $saved;
        });
    }

    /**
     * The settings of the key as stored, in the order and with the keys of its defaults.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    private static function normal(AutomationKey $key, array $stored): array
    {
        $settings = [];

        foreach ($key->defaults() as $name => $default) {
            $settings[$name] = array_key_exists($name, $stored) ? $stored[$name] : $default;
        }

        return $settings;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, array<int, mixed>>  $errors
     */
    private static function enabled(array $input, array &$errors): ?bool
    {
        $value = $input['enabled'] ?? null;

        if ($value === null) {
            $errors['enabled'] = [__('field.required')];

            return null;
        }

        // the values of Laravel's `boolean` rule (not 'true'/'false')
        $enabled = in_array($value, [true, 1, '1'], true) ? true : (in_array($value, [false, 0, '0'], true) ? false : null);

        if ($enabled === null) {
            $errors['enabled'] = [__('field.boolean')];
        }

        return $enabled;
    }

    /**
     * The settings sent that belong to the key, checked for their form.
     *
     * @param  array<array-key, mixed>  $input
     * @param  array<string, array<int, mixed>>  $errors
     * @return array<string, mixed>
     */
    private static function settings(array $input, AutomationKey $key, array &$errors): array
    {
        $settings = $input['settings'] ?? [];

        if (! is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            $errors['settings'] = [__('field.settings.object')];

            return [];
        }

        $sent = array_intersect_key($settings, $key->defaults());

        if (array_key_exists('days', $sent) && ! (is_int($sent['days']) && $sent['days'] >= AutomationKey::MIN_DAYS && $sent['days'] <= AutomationKey::MAX_DAYS)) {
            $errors['settings.days'] = [__('field.settings.days', ['min' => AutomationKey::MIN_DAYS, 'max' => AutomationKey::MAX_DAYS])];
        }

        return $sent;
    }
}
