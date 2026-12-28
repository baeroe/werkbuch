<?php

namespace Tests\Feature\Access;

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\GitHub\DisconnectGitHub;
use App\GitHub\Manifest;
use App\Models\AgentConfig;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\GitHubApp;
use App\Models\GitHubInstallation;
use App\Models\Organization;
use App\Models\Page;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Runner;
use App\Models\Template;
use App\Models\User;
use App\Models\View;
use App\Models\Webhook;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\RunTokens;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use LogicException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Support\FakeGitHub;

/**
 * The world every row of the rights matrix runs in: the organization with a logo, the public project WEB and the private
 * project OPS, and one account per column. `project($column)` is the project a column acts on: OPS for the outsider of
 * the private project, WEB for everybody else.
 */
final class MatrixWorld
{
    /** The false GitHub of `github()`. */
    public ?FakeGitHub $fakeGitHub = null;

    /** The columns of the matrix, one kind of account each. */
    public const COLUMNS = [
        'org_admin', 'project_admin', 'project_member', 'project_viewer', 'outsider_public', 'outsider_private', 'default_bot',
        'run_token',
    ];

    public const PASSWORD = 'matrix-password';

    /**
     * @param  array<string, User>  $accounts
     */
    private function __construct(
        private readonly array $accounts,
        public readonly Project $web,
        public readonly Project $ops,
        /** Another person, member of WEB, not its lead: the account rows act on. */
        public readonly User $target,
        /** A bot run by the project admin. */
        public readonly User $bot,
        public readonly Media $logo,
    ) {}

    public static function build(): self
    {
        Storage::fake('local');

        $person = fn (string $name) => User::factory()->create(['name' => $name, 'password' => self::PASSWORD]);

        $orgAdmin = User::factory()->admin()->create(['name' => 'Org Admin', 'password' => self::PASSWORD]);
        $projectAdmin = $person('Project Admin');
        $member = $person('Project Member');
        $viewer = $person('Project Viewer');
        $target = $person('Target');

        $web = Project::factory()->identifier('WEB')->public()->create(['lead_id' => $projectAdmin->id]);
        $ops = Project::factory()->identifier('OPS')->private()->create(['lead_id' => $projectAdmin->id]);

        $roles = app(RoleAssignments::class);

        foreach ([$web, $ops] as $project) {
            $roles->setProjectRole($projectAdmin, $project, ProjectRole::Admin);
            $roles->setProjectRole($member, $project, ProjectRole::Member);
            $roles->setProjectRole($viewer, $project, ProjectRole::Viewer);
        }

        $roles->setProjectRole($target, $web, ProjectRole::Member);

        // the agent of the column `run_token` (spec 11.2): a bot of the project admin, member of WEB, acting through the
        // token of a run of its own
        $agent = AgentConfig::factory()->create(['bot_id' => User::factory()->bot($projectAdmin)->create(['name' => 'Matrix Agent'])])->bot;
        $roles->setProjectRole($agent, $web, ProjectRole::Member);
        // an agent may set In Progress there (spec Agenten 5.3), so the column moves items as members do
        $workflow = Workflow::query()->findOrFail($web->workflow_id);
        $workflow->forceFill(['agent_extra_states' => [$workflow->states()->where('name', 'In Progress')->value('id')]])->save();

        return new self(
            [
                'org_admin' => $orgAdmin,
                'project_admin' => $projectAdmin,
                'project_member' => $member,
                'project_viewer' => $viewer,
                'outsider_public' => $person('Outsider Public'),
                'outsider_private' => $person('Outsider Private'),
                'default_bot' => User::defaultBot(),
                'run_token' => $agent,
            ],
            $web,
            $ops,
            $target,
            User::factory()->bot($projectAdmin)->create(['name' => 'Matrix Bot']),
            Organization::current()->addMediaFromBase64(imageDataUrl())->usingFileName('logo.png')->toMediaCollection('logo'),
        );
    }

    public function account(string $column): User
    {
        return $this->accounts[$column] ?? throw new InvalidArgumentException("Unknown matrix column [{$column}].");
    }

    /**
     * How the column acts: as its account, the column `run_token` through the token of a `task` of the agent in WEB.
     */
    public function actor(string $column): Actor
    {
        $account = $this->account($column);

        if ($column !== 'run_token') {
            return actor($account);
        }

        $run = AgentRun::factory()->create(['bot_id' => $account->id, 'work_item_id' => $this->item($column)->id]);
        RunTokens::issue($run);

        return new Actor($account, Actor::VIA_API, token: PersonalAccessToken::query()->where('agent_run_id', $run->id)->sole());
    }

    /**
     * The project the column acts on: OPS for the outsider of the private project, WEB for everybody else.
     */
    public function project(string $column): Project
    {
        return $column === 'outsider_private' ? $this->ops : $this->web;
    }

    /**
     * A fresh item in the project of the column, created by the project admin, in the states of WorkItemFactory named
     * (`closed`, `archived`, `epic`). Only through the factory: no events, no subscribers.
     */
    public function item(string $column, string ...$states): WorkItem
    {
        $factory = WorkItem::factory()->state([
            'project_id' => $this->project($column)->id,
            'created_by' => $this->account('project_admin')->id,
        ]);

        foreach ($states as $state) {
            $factory = $factory->{$state}();
        }

        return $factory->create();
    }

    /**
     * A fresh run of the agent of the column `run_token` at a fresh item of the project of the column, queued unless
     * the attributes say otherwise; through the factory: no events, no token.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function run(string $column, array $attributes = []): AgentRun
    {
        return AgentRun::factory()->create(['bot_id' => $this->account('run_token')->id, 'work_item_id' => $this->item($column)->id, ...$attributes]);
    }

    /**
     * A fresh item of the project of the column, assigned to the agent of the column `run_token`, whose strand waits
     * since GitHub was disconnected; the project has its repo again (WEBU-28). Through the factories: no events.
     */
    public function resumable(string $column): WorkItem
    {
        $this->github($column);
        $item = $this->item($column);
        // the bot works here as an agent only with every step of the agents at the workflow (AgentFlow::refusal, A647)
        $workflow = Workflow::query()->findOrFail($this->project($column)->workflow_id);
        $states = $workflow->states->pluck('id', 'name');
        $workflow->forceFill(['agent_states' => [
            'working' => $states['In Progress'], 'review' => $states['Pending'], 'merged' => $states['Done'],
        ]])->save();
        $item->forceFill(['assignee_id' => $this->account('run_token')->id])->save();
        AgentThread::factory()->create([
            'bot_id' => $this->account('run_token')->id, 'work_item_id' => $item->id,
            'status' => AgentThread::PAUSED, 'pause_reason' => DisconnectGitHub::REASON,
        ]);

        return $item;
    }

    /** A fresh runner with Claude Code signed in, of the org admin; through the factory: no events. */
    public function runner(): Runner
    {
        return Runner::factory()->create(['created_by' => $this->account('org_admin')->id]);
    }

    /** A fresh page at the top of the wiki of the project of the column, by the project admin, through the factory: no events. */
    public function page(string $column): Page
    {
        return Page::factory()->create([
            'project_id' => $this->project($column)->id,
            'created_by' => $this->account('project_admin')->id,
        ]);
    }

    /** A fresh template in the project of the column, by the project admin, through the factory: no events. */
    public function template(string $column): Template
    {
        return Template::factory()->create([
            'project_id' => $this->project($column)->id,
            'created_by' => $this->account('project_admin')->id,
        ]);
    }

    /** A fresh view of the target (a member of WEB, none of the columns), through the factory: no events. */
    public function view(): View
    {
        return View::factory()->create(['created_by' => $this->target->id]);
    }

    /**
     * A fresh webhook of the organization (`work_item.*`) at https://receiver.example.com/hook, created by the org admin,
     * through the factory: no events. Its receiver resolves to a public address and answers every request with `ok`
     * (K11): a ping or a redelivery of the matrix sends nothing out and asks no DNS.
     */
    public function webhook(): Webhook
    {
        resolver(['receiver.example.com' => ['93.184.216.34']]);
        Http::fake(['*' => Http::response('ok')]);

        return Webhook::factory()->create(['created_by' => $this->account('org_admin')->id, 'url' => 'https://receiver.example.com/hook']);
    }

    /**
     * The GitHub app with an installation and the repo `feldwerk/website` behind a false GitHub (once per world), and,
     * with a column, that repo as the repo of the project of the column (WEBU-24). Through the factories: no events.
     */
    public function github(?string $column = null): ?ProjectRepository
    {
        if (GitHubApp::query()->doesntExist()) {
            $this->fakeGitHub = FakeGitHub::connected();
        }

        if ($column === null) {
            return null;
        }

        return ProjectRepository::query()->where('project_id', $this->project($column)->id)->first() ?? FakeGitHub::link($this->project($column));
    }

    /**
     * The repo of the project of the column with a failed job 7001 (its log) in the finished workflow run 9001, the
     * installation with `actions: write` (WEBU-256).
     */
    public function ci(string $column): ProjectRepository
    {
        $link = $this->github($column) ?? throw new LogicException('A column has a project.');
        $fake = $this->fakeGitHub ?? throw new LogicException('The world has no false GitHub.');
        $fake->jobs[7_001] = FakeGitHub::jobJson(7_001, 9_001);
        $fake->jobLogs[7_001] = "FAILED Tests\\Feature\\WikiTest\n";
        $fake->runs[9_001] = FakeGitHub::runJson(9_001);
        $fake->environments['production'] = ['secrets' => ['APP_KEY'], 'variables' => ['APP_URL' => 'https://feldwerk.example.com']];
        GitHubInstallation::query()->update(['permissions' => json_encode(Manifest::PERMISSIONS)]);

        return $link;
    }
}
