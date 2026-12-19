<?php

namespace App\Actions\Agents;

use App\Access\Authorize;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Project;
use App\Models\ProjectVariable;
use App\Support\Actor;
use App\Support\ProjectLock;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Sets the variables of a project as a whole (WEBU-176, spec Projekt-Variablen 4 and 6): `variables`, a list of at most
 * 30 `{name, value}`. A name is a POSIX name of at most 64 characters, unique, and not `WERKBUCH_…` or `GIT_…` (the
 * runner sets those); a value 1 to 8000 characters without NUL. A value left empty (`null`, `''`) keeps the stored one of
 * that name; a name without a stored value needs one. `project.manage` (`manageAgentSettings`), under the lock of the
 * project. A real change writes `project.variables_updated` with the names `added`, `replaced` and `removed`, never a
 * value. Every error comes in one 422.
 */
final class SetProjectVariables
{
    use AsAction;

    public const MAX = 30;

    public const NAME_MAX = 64;

    public const VALUE_MAX = 8000;

    /** A POSIX name of at most NAME_MAX characters. */
    public const NAME = '/^[A-Za-z_][A-Za-z0-9_]{0,63}\z/';

    /** The prefixes the runner sets itself, in any case. */
    public const RESERVED = '/^(WERKBUCH|GIT)_/i';

    /**
     * @param  array<array-key, mixed>  $input  `variables`
     * @return Collection<int, ProjectVariable> the variables afterwards, by name
     *
     * @throws Problem 403, 404
     * @throws ValidationException
     */
    public function handle(Actor $actor, Project|string $project, array $input): Collection
    {
        $project = is_string($project) ? (Project::findByReference($project) ?? throw Problem::notFound()) : $project;
        Authorize::check($actor, 'manageAgentSettings', $project);

        return DB::transaction(function () use ($actor, $project, $input): Collection {
            $locked = ProjectLock::lock($project);
            $rows = ProjectVariable::query()->where('project_id', $locked->id)->get()->keyBy('name');
            // a value that cannot be decrypted (a new APP_KEY) is nothing to keep: a value sent replaces it
            $stored = $rows->map(fn (ProjectVariable $row): ?string => $row->storedValue())->all();
            $next = self::validate($input, $stored);

            self::write($actor, $locked, $stored, $next);

            return ProjectVariable::query()->where('project_id', $locked->id)->orderBy('name')->get();
        }, 3);
    }

    /**
     * Sets one variable, the answer to a secret question (WEBU-245, spec Zu tun 6.3), and keeps the others as they are.
     * The caller has checked the right, the name and the value as validate() does, and holds the lock of the project.
     *
     * @throws ValidationException at `value` when the project has MAX variables and this would be one more
     */
    public static function put(Actor $actor, Project $locked, string $name, string $value): void
    {
        $rows = ProjectVariable::query()->where('project_id', $locked->id)->get()->keyBy('name');
        if (! $rows->has($name) && $rows->count() >= self::MAX) {
            throw ValidationException::withMessages(['value' => __('field.variables.invalid', ['max' => self::MAX])]);
        }
        $stored = $rows->map(fn (ProjectVariable $row): ?string => $row->storedValue())->all();

        self::write($actor, $locked, $stored, [...$stored, $name => $value], keep: true);
    }

    /**
     * Writes the variables `$next` over `$stored` and records what changed; `$keep` leaves the names `$next` lacks.
     *
     * @param  array<string, string|null>  $stored
     * @param  array<string, string|null>  $next
     */
    private static function write(Actor $actor, Project $locked, array $stored, array $next, bool $keep = false): void
    {
        $added = array_values(array_diff(array_keys($next), array_keys($stored)));
        $removed = $keep ? [] : array_values(array_diff(array_keys($stored), array_keys($next)));
        $replaced = array_keys(array_filter($next, fn (?string $value, string $name) => array_key_exists($name, $stored) && $stored[$name] !== $value, ARRAY_FILTER_USE_BOTH));
        if ($added === [] && $removed === [] && $replaced === []) {
            return;
        }

        // replaced as deleted and created anew: updating a row compares with its old value, which may not decrypt
        ProjectVariable::query()->where('project_id', $locked->id)->whereIn('name', [...$removed, ...$replaced])->delete();
        foreach ([...$added, ...$replaced] as $name) {
            ProjectVariable::query()->create(['project_id' => $locked->id, 'name' => $name, 'value' => $next[$name]]);
        }
        sort($added, SORT_STRING);
        sort($replaced, SORT_STRING);
        sort($removed, SORT_STRING);
        EventRecorder::record(EventType::ProjectVariablesUpdated, $actor, $locked, $locked, meta: ['added' => $added, 'replaced' => $replaced, 'removed' => $removed]);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, string|null>  $stored  name → value, `null` where it cannot be decrypted
     * @return array<string, string> name → value
     *
     * @throws ValidationException
     */
    private static function validate(array $input, array $stored): array
    {
        $list = $input['variables'] ?? null;
        if (! array_key_exists('variables', $input)) {
            throw ValidationException::withMessages(['variables' => __('field.required')]);
        }
        if (! is_array($list) || ! array_is_list($list) || count($list) > self::MAX) {
            throw ValidationException::withMessages(['variables' => __('field.variables.invalid', ['max' => self::MAX])]);
        }

        $errors = [];
        $next = [];
        foreach ($list as $i => $entry) {
            $name = is_array($entry) ? ($entry['name'] ?? null) : null;
            $value = is_array($entry) ? ($entry['value'] ?? null) : null;
            $error = match (true) {
                ! is_string($name) || preg_match(self::NAME, $name) !== 1 => __('field.variable.name_invalid', ['max' => self::NAME_MAX]),
                preg_match(self::RESERVED, $name) === 1 => __('field.variable.name_reserved'),
                array_key_exists($name, $next) => __('field.variable.name_taken'),
                default => null,
            };
            if ($error !== null) {
                $errors["variables.{$i}.name"] = $error;

                continue;
            }
            /** @var string $name */
            $kept = $value === null || $value === '';
            $value = $kept ? ($stored[$name] ?? null) : $value;
            $error = match (true) {
                $value === null => __('field.variable.value_required'),
                $kept => null,
                ! is_string($value) || mb_strlen($value) > self::VALUE_MAX || str_contains($value, "\0") => __('field.variable.value_invalid', ['max' => self::VALUE_MAX]),
                default => null,
            };
            if ($error !== null) {
                $errors["variables.{$i}.value"] = $error;
            }
            $next[$name] = is_string($value) ? $value : '';
        }

        return $errors === [] ? $next : throw ValidationException::withMessages($errors);
    }
}
