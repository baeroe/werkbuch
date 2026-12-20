<?php

namespace App\Models;

use App\Enums\Locale;
use App\Rules\ImageDataUrl;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * The one organization of the installation; its row is created by the migration. The manager makes its round every
 * `manager_interval` minutes and files bugs of werkbuch itself in `werkbuch_project_id` (spec Klaus 8.2, 8.3). Its logo is the media collection `logo`.
 *
 * @property string $id
 * @property string $name
 * @property Locale $locale
 * @property string $timezone
 * @property int $week_start
 * @property int $manager_interval
 * @property string|null $werkbuch_project_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'locale', 'timezone', 'week_start', 'manager_interval', 'werkbuch_project_id'])]
final class Organization extends Model implements HasMedia
{
    use HasUlids, InteractsWithMedia;

    protected $table = 'organization';

    /**
     * The organization, loaded once per request (AppServiceProvider binds it scoped).
     */
    public static function current(): self
    {
        return app(self::class);
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('logo')->singleFile()->acceptsMimeTypes(ImageDataUrl::MIME_TYPES);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'locale' => Locale::class,
            'week_start' => 'int',
            'manager_interval' => 'int',
        ];
    }
}
