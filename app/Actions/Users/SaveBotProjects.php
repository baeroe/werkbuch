<?php

namespace App\Actions\Users;

use App\Access\Authorize;
use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Access\Visibility;
use App\Actions\Projects\AddMember;
use App\Actions\Projects\RemoveMember;
use App\Actions\Projects\UpdateMemberRole;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Support\Actor;
use App\Support\CatalogLock;
use App\Support\Ids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Keeps the projects of a bot at the bot (org admins, WEBU-273): `all` makes it a member of every project that is not
 * archived, also of the ones created or restored later and, once it is reactivated, of the ones it missed (`join`); otherwise `project_ids` are exactly its projects,
 * an empty list none. Every chosen project gets `role`. Archived projects are left as they are. The memberships change
 * through AddMember, UpdateMemberRole and RemoveMember, with their events and what follows them (a run of the bot in a
 * project it leaves ends as when a member is removed).
 */
final class SaveBotProjects
{
    use AsAction;

    /** The keys of the input the action reads (the OpenAPI document holds its body against them). */
    public const FIELDS = ['all', 'role', 'project_ids'];

    /**
     * @param  array<string, mixed>  $input  `all`, `role`, `project_ids`
     *
     * @throws Problem 403, 404, 409 `disabled`
     * @throws ValidationException
     */
    public function handle(Actor $actor, User $bot, array $input): User
    {
        Authorize::check($actor, 'manageBotProjects', $bot);

        if (! $bot->isBot()) {
            throw Problem::notFound();
        }

        if ($bot->disabled_at !== null) {
            throw Problem::conflict('disabled');
        }

        if (array_key_exists('project_ids', $input)) {
            $input['project_ids'] = Ids::normalize($input['project_ids']);
        }

        DB::transaction(function () use ($actor, $bot, $input): void {
            // a project created or restored meanwhile waits and then sees the setting (organisation, then project)
            CatalogLock::take();

            $valid = Validator::make($input, [
                'all' => ['required', 'boolean'],
                'role' => ['sometimes', 'string', Rule::enum(ProjectRole::class)],
                'project_ids' => ['exclude_if:all,true', 'present', 'array', 'max:1000'],
                'project_ids.*' => ['bail', 'string', 'ulid', 'distinct', Rule::exists('projects', 'id')->whereNull('archived_at')->whereNull('deleting_at')],
            ], [
                'role.string' => __('field.project_role.unknown'),
                'role.enum' => __('field.project_role.unknown'),
                'project_ids.present' => __('field.project_ids.required'),
                'project_ids.array' => __('field.project_ids.required'),
                'project_ids.max' => __('field.project_ids.required'),
                'project_ids.*.string' => __('field.project_ids.unknown'),
                'project_ids.*.ulid' => __('field.project_ids.unknown'),
                'project_ids.*.distinct' => __('field.project_ids.unknown'),
                'project_ids.*.exists' => __('field.project_ids.unknown'),
            ])->validate();

            // the setting as stored, also for a model made before the columns had their defaults read
            $bot->refresh();
            $all = (bool) $valid['all'];
            $role = ProjectRole::from((string) ($valid['role'] ?? ProjectRole::Member->value));
            $chosen = $all ? null : array_flip($valid['project_ids']);

            $changes = array_filter([
                'all_projects' => $bot->all_projects !== $all ? ['old' => $bot->all_projects, 'new' => $all] : null,
                'projects_role' => $bot->projects_role !== $role->value ? ['old' => $bot->projects_role, 'new' => $role->value] : null,
            ]);

            // first the setting: RemoveMember refuses a bot that is in every project
            if ($changes !== []) {
                $bot->update(['all_projects' => $all, 'projects_role' => $role->value]);
                EventRecorder::record(EventType::UserUpdated, $actor, $bot, null, $changes);
            }

            $mine = ProjectMember::query()->where('user_id', $bot->id)->pluck('project_id')->flip();
            $projects = Project::query()->whereNull('archived_at')->whereNull('deleting_at')->orderBy('id')->get();

            foreach ($projects as $project) {
                $member = $mine->has($project->id);
                $wanted = $chosen === null || array_key_exists($project->id, $chosen);

                if ($wanted && ! $member) {
                    AddMember::run($actor, $project, ['user_id' => $bot->id, 'role' => $role->value]);
                } elseif ($wanted) {
                    UpdateMemberRole::run($actor, $project, $bot, $role->value);
                } elseif ($member) {
                    RemoveMember::run($actor, $project, $bot);
                }
            }
        });

        Visibility::forget();

        return $bot->refresh();
    }

    /**
     * Makes the active bots that are in all projects members, with their role, of the projects that are not archived and
     * lack them: of a project just created or restored (CreateProject, ArchiveProject), or of every project for a bot
     * just reactivated (ReactivateUser). Inside their transaction, after the lock of the organisation.
     */
    public static function join(Actor $actor, ?Project $project = null, ?User $bot = null): void
    {
        $bots = User::query()->where('all_projects', true)->whereNull('disabled_at')
            ->when($bot, fn (Builder $query, User $bot) => $query->whereKey($bot->id))->orderBy('id')->get();
        $projects = Project::query()->whereNull('archived_at')->whereNull('deleting_at')
            ->when($project, fn (Builder $query, Project $project) => $query->whereKey($project->id))->orderBy('id')->get();
        $members = ProjectMember::query()->whereIn('user_id', $bots->modelKeys())->whereIn('project_id', $projects->modelKeys())->get()
            ->mapWithKeys(fn (ProjectMember $member) => ["{$member->project_id}/{$member->user_id}" => true]);
        $roles = app(RoleAssignments::class);

        foreach ($projects as $each) {
            foreach ($bots->reject(fn (User $candidate) => $members->has("{$each->id}/{$candidate->id}")) as $joining) {
                $roles->setProjectRole($joining, $each, ProjectRole::from($joining->projects_role));
                EventRecorder::record(EventType::ProjectMemberAdded, $actor, $each, $each, [
                    'member' => ['old' => null, 'new' => ['user_id' => $joining->id, 'role' => $joining->projects_role]],
                ]);
            }
        }
    }
}
