<?php

namespace App\Support;

use App\Domain\Automations\AutomationKey;
use App\Models\Automation;

/**
 * The automations of the organisation as they stand (spec 4.13, WEBU-73: one setting for every project): a key without
 * a row has the switch its key starts with (AutomationKey::enabledByDefault(): off, but link_references) and the
 * settings it starts with (AutomationKey::defaults()), as an unsaved model. Reads without a lock; SaveAutomation writes
 * under the catalog lock.
 */
final class Automations
{
    /**
     * All five in the order of AutomationKey::cases(), in one query.
     *
     * @return array<string, Automation> key → automation
     */
    public static function of(): array
    {
        $stored = Automation::query()->get()->keyBy(fn (Automation $a) => $a->key->value);
        $all = [];

        foreach (AutomationKey::cases() as $key) {
            $all[$key->value] = $stored->get($key->value) ?? self::unsaved($key);
        }

        return $all;
    }

    /** The automation of this key when it is switched on (without a row: when its key starts on), else null. */
    public static function enabled(AutomationKey $key): ?Automation
    {
        $stored = Automation::query()->where('key', $key)->first();

        if ($stored === null) {
            return $key->enabledByDefault() ? self::unsaved($key) : null;
        }

        return $stored->enabled ? $stored : null;
    }

    /** A key without a row: as its key starts, with its defaults. */
    public static function unsaved(AutomationKey $key): Automation
    {
        return new Automation(['key' => $key, 'enabled' => $key->enabledByDefault(), 'settings' => $key->defaults()]);
    }
}
