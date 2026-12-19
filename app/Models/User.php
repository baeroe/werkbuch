<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Enums\Locale;
use App\Notifications\ResetPasswordNotification;
use App\Rules\ImageDataUrl;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Scout\Searchable;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Permission\Traits\HasRoles;

/**
 * An account: a person or a bot (spec 4.2). Its avatar is the media collection `avatar`. A person may sign in with a
 * second factor (Fortify's TOTP with eight recovery codes, each good for one sign-in: App\Actions\Auth\PassTwoFactorChallenge).
 *
 * @property string $id
 * @property AccountType $type
 * @property string $name
 * @property string $handle
 * @property bool $is_default_bot
 * @property string|null $owner_id
 * @property string|null $description
 * @property bool $wakes_agents
 * @property bool $all_projects
 * @property string $projects_role
 * @property string|null $email
 * @property string|null $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property Locale|null $locale
 * @property string|null $timezone
 * @property Carbon|null $disabled_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'type', 'name', 'handle', 'is_default_bot', 'owner_id', 'description', 'wakes_agents', 'all_projects', 'projects_role', 'email', 'password', 'locale', 'timezone',
    'disabled_at', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at',
])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'default_bot_guard'])]
class User extends Authenticatable implements HasLocalePreference, HasMedia
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, HasUlids, InteractsWithMedia, Notifiable, Searchable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'locale' => Locale::class,
            'is_default_bot' => 'boolean',
            'wakes_agents' => 'boolean',
            'all_projects' => 'boolean',
            'disabled_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * The search document (index `users`): name and handle to search, type and whether the account is disabled to
     * filter by.
     *
     * @return array{id: string, name: string, handle: string, type: string, disabled: bool}
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'handle' => $this->handle,
            'type' => $this->type->value,
            'disabled' => $this->isDisabled(),
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('avatar')->singleFile()->acceptsMimeTypes(ImageDataUrl::MIME_TYPES);
    }

    /**
     * The bot that acts for the system (automations, imports); the setup creates exactly one.
     */
    public static function defaultBot(): self
    {
        return self::query()->where('is_default_bot', true)->sole();
    }

    /**
     * The person who runs this bot.
     *
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(self::class, 'owner_id');
    }

    /**
     * The stored notification choices of the account (spec 4.14); a missing one is the default.
     *
     * @return HasMany<NotificationPreference, $this>
     */
    public function notificationPreferences(): HasMany
    {
        return $this->hasMany(NotificationPreference::class);
    }

    /**
     * The interface language of this account: its own, else the default of the organization.
     */
    public function effectiveLocale(): Locale
    {
        return $this->locale ?? Organization::current()->locale;
    }

    /**
     * The time zone of this account: its own, else the one of the organization.
     */
    public function effectiveTimezone(): string
    {
        return $this->timezone ?? Organization::current()->timezone;
    }

    /**
     * The language of notifications and mails for this account.
     */
    public function preferredLocale(): string
    {
        return $this->effectiveLocale()->value;
    }

    /**
     * The recovery codes that are left (Fortify's, typed).
     *
     * @return list<string>
     */
    public function recoveryCodes(): array
    {
        /** @var list<string> $codes */
        $codes = json_decode(Fortify::currentEncrypter()->decrypt((string) $this->two_factor_recovery_codes), true);

        return $codes;
    }

    public function isPerson(): bool
    {
        return $this->type === AccountType::Person;
    }

    public function isBot(): bool
    {
        return $this->type === AccountType::Bot;
    }

    /**
     * The projects the account is a member of that are not archived (nor being deleted), by ULID (WEBU-273).
     *
     * @return list<string>
     */
    public function activeProjectIds(): array
    {
        // no pluck(): its inferred type would leak into the Collection types of Scramble (the OpenAPI document)
        $projects = Project::query()->whereNull('archived_at')->whereNull('deleting_at')
            ->whereIn('id', ProjectMember::query()->where('user_id', $this->id)->select('project_id'))
            ->orderBy('id')->get(['id'])->all();

        return array_values(array_map(fn (Project $project): string => $project->id, $projects));
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * The reset link goes only to active people, in the language of the account; for everyone else nothing goes out,
     * while the form answers the same (App\Http\Controllers\Auth\PasswordResetLinkController). It only hands the
     * notification on: the mail queues itself with its own retries (ResetPasswordNotification).
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        if ($this->isDisabled() || ! $this->isPerson()) {
            return;
        }

        $this->notify((new ResetPasswordNotification($token))->locale($this->preferredLocale()));
    }
}
