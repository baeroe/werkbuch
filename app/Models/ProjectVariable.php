<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A variable of a project the setup and stop commands of a worktree get (WEBU-176, spec Projekt-Variablen 4). The value
 * is stored encrypted with APP_KEY and never leaves the model by toArray() or toJson(); everything else shows the name.
 *
 * @property string $id
 * @property string $project_id
 * @property string $name
 * @property string $value
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['project_id', 'name', 'value'])]
#[Hidden(['value'])]
final class ProjectVariable extends Model
{
    use HasUlids;

    /** The value; `null` when it cannot be decrypted (a new APP_KEY). */
    public function storedValue(): ?string
    {
        try {
            return $this->getAttribute('value');
        } catch (DecryptException) {
            return null;
        }
    }

    protected function casts(): array
    {
        return ['value' => 'encrypted'];
    }
}
