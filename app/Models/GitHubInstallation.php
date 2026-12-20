<?php

namespace App\Models;

use App\Domain\GitHub\RepoPermissions;
use App\GitHub\Manifest;
use Carbon\CarbonImmutable;
use Database\Factories\GitHubInstallationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An installation of an app on its GitHub account (spec 10.2, A680: a private app installs only there). Uninstalled at GitHub it keeps its row with `removed_at`
 * (its repos are removed too, A512); suspended it gives no tokens.
 *
 * @property string $id
 * @property string $github_app_id
 * @property int $installation_id
 * @property string $account_login
 * @property string $account_type
 * @property string $repository_selection
 * @property array<string, string>|null $permissions what the owner accepted (null until the next read of GitHub)
 * @property CarbonImmutable|null $suspended_at
 * @property CarbonImmutable|null $removed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read GitHubApp $app
 */
#[Fillable(['github_app_id', 'installation_id', 'account_login', 'account_type', 'repository_selection', 'permissions', 'suspended_at', 'removed_at'])]
final class GitHubInstallation extends Model
{
    /** @use HasFactory<GitHubInstallationFactory> */
    use HasFactory, HasUlids;

    protected $table = 'github_installations';

    protected function casts(): array
    {
        return ['installation_id' => 'integer', 'permissions' => 'array', 'suspended_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<GitHubApp, $this> */
    public function app(): BelongsTo
    {
        return $this->belongsTo(GitHubApp::class, 'github_app_id');
    }

    /** @return HasMany<GitHubRepository, $this> */
    public function repositories(): HasMany
    {
        return $this->hasMany(GitHubRepository::class, 'installation_id');
    }

    /** Whether the owner accepted `workflows: write` for it (WEBU-142): only then may a token ask for it. */
    public function grantsWorkflows(): bool
    {
        return ($this->permissions['workflows'] ?? null) === 'write';
    }

    /**
     * The permissions of the manifest the owner has not accepted for it (WEBU-256), null until werkbuch read them.
     *
     * @return array<string, string>|null
     */
    public function missingPermissions(): ?array
    {
        return $this->permissions === null ? null : RepoPermissions::missing(Manifest::PERMISSIONS, $this->permissions);
    }

    /** Whether it can give tokens: installed and not suspended. */
    public function usable(): bool
    {
        return $this->removed_at === null && $this->suspended_at === null;
    }
}
