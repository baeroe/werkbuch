<?php

namespace App\Actions\Automations;

use App\Models\Automation;
use App\Support\Actor;
use App\Support\Automations;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The five automations of the organisation (spec 4.13, A346, WEBU-73) for every account: always five, in the order of
 * AutomationKey::cases(), a key without a row as the key starts (AutomationKey::enabledByDefault(), no id). One query,
 * however many are stored.
 */
final class ListAutomations
{
    use AsAction;

    /**
     * @return list<Automation>
     */
    public function handle(Actor $actor): array
    {
        return array_values(Automations::of());
    }
}
