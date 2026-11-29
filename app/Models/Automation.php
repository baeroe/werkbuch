<?php

namespace App\Models;

use App\Domain\Automations\AutomationKey;
use Database\Factories\AutomationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One of the five automations of the organisation (spec 4.13, AutomationKey, WEBU-73: one row per key, for every
 * project), on or off, with its settings (`days` of the nightly ones). A key without a row is as it starts
 * (AutomationKey::enabledByDefault(): off, but link_references) with its defaults.
 *
 * @property string $id
 * @property AutomationKey $key
 * @property bool $enabled
 * @property array<string, mixed> $settings
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['key', 'enabled', 'settings'])]
final class Automation extends Model
{
    /** @use HasFactory<AutomationFactory> */
    use HasFactory, HasUlids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['key' => AutomationKey::class, 'enabled' => 'bool', 'settings' => 'array'];
    }
}
