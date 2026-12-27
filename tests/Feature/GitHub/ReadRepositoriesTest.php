<?php

use App\Actions\GitHub\LinkRepository;
use App\Domain\Releases\TagPatterns;
use App\Events\EventType;
use App\Models\GitHubInstallation;
use App\Models\GitHubRepository;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * Other repos a run may read (WEBU-301): the admins of a project let its runs read more repos of the installation of its
 * repo; a claim hands them with a token of their own that only reads, the repo of the run keeps its token as before.
 */

beforeEach(function () {
    $this->github = FakeGitHub::connected();
    $installation = GitHubInstallation::query()->where('installation_id', 55_000_001)->sole();
    $this->docs = GitHubRepository::factory()->create(['installation_id' => $installation->id, 'github_id' => 700_000_011, 'full_name' => 'feldwerk/docs', 'html_url' => 'https://github.com/feldwerk/docs', 'default_branch' => 'trunk']);
    $this->api = GitHubRepository::factory()->create(['installation_id' => $installation->id, 'github_id' => 700_000_012, 'full_name' => 'feldwerk/api', 'html_url' => 'https://github.com/feldwerk/api']);
    $this->project = Project::factory()->identifier('WEB')->create();
});

it('lets the admins of a project choose other repos of the same installation to read', function () {
    $this->actingAs(User::factory()->admin()->create(), 'web');

    $this->putJson('/api/v1/projects/WEB/repository', ['repository_id' => 'feldwerk/website', 'read_repository_ids' => ['feldwerk/docs', $this->api->id, 'feldwerk/docs']])->assertOk()
        ->assertJsonPath('data.read_repositories', [['id' => $this->api->id, 'full_name' => 'feldwerk/api'], ['id' => $this->docs->id, 'full_name' => 'feldwerk/docs']]);
    expect(eventsOf(EventType::ProjectRepositoryChanged)->last()->changes['read_repositories'])->toBe(['old' => [], 'new' => ['feldwerk/api', 'feldwerk/docs']]);

    // left out they stay; `null` takes them away
    $this->putJson('/api/v1/projects/WEB/repository', ['repository_id' => 'feldwerk/website', 'base_branch' => 'main'])->assertOk()->assertJsonCount(2, 'data.read_repositories');
    $this->putJson('/api/v1/projects/WEB/repository', ['repository_id' => 'feldwerk/website', 'read_repository_ids' => null])->assertOk()->assertJsonPath('data.read_repositories', []);
    expect(eventsOf(EventType::ProjectRepositoryChanged)->last()->changes)->toBe(['read_repositories' => ['old' => ['feldwerk/api', 'feldwerk/docs'], 'new' => []]]);

    // another repo starts without
    $this->putJson('/api/v1/projects/WEB/repository', ['repository_id' => 'feldwerk/website', 'read_repository_ids' => ['feldwerk/docs']])->assertOk();
    $this->putJson('/api/v1/projects/WEB/repository', ['repository_id' => 'feldwerk/api'])->assertOk()->assertJsonPath('data.read_repositories', []);
});

it('refuses a repo of another installation, the repo itself, a removed one and too many', function () {
    $this->github->secondApp();
    $removed = GitHubRepository::factory()->create(['installation_id' => $this->docs->installation_id, 'full_name' => 'feldwerk/old', 'removed_at' => now()]);
    $this->actingAs(User::factory()->admin()->create(), 'web');

    foreach ([['feldwerk-labs/app'], ['feldwerk/website'], [$removed->id], ['feldwerk/none'], [42], 'feldwerk/docs', array_fill(0, LinkRepository::READ_MAX + 1, 'feldwerk/docs')] as $reads) {
        $this->putJson('/api/v1/projects/WEB/repository', ['repository_id' => 'feldwerk/website', 'read_repository_ids' => $reads])->assertUnprocessable()
            ->assertJsonPath('errors.read_repository_ids.0', __('field.read_repository_ids.invalid', ['max' => LinkRepository::READ_MAX]));
    }
});

it('hands a run the repos it may read with a token that only reads, its own repo as before', function () {
    $link = FakeGitHub::link($this->project);
    $link->update(['read_repository_ids' => [$this->docs->id, $this->api->id]]);
    $agent = AgentWorld::agent([$this->project]);
    [, $token] = AgentWorld::runner();
    AgentWorld::run($agent, $this->project, 'task');

    $run = $this->postJson('/api/runner/claim', [], AgentWorld::headers($token))->assertOk()->json('run');

    expect($run['git'])->toMatchArray(['repo_url' => 'https://github.com/feldwerk/website.git', 'token' => $this->github->tokens[0]])
        ->and($run['repositories'])->toBe([
            ['project' => null, 'full_name' => 'feldwerk/api', 'repo_url' => 'https://github.com/feldwerk/api.git', 'default_branch' => 'main', 'token' => $this->github->tokens[1], 'expires_at' => $run['repositories'][0]['expires_at']],
            ['project' => null, 'full_name' => 'feldwerk/docs', 'repo_url' => 'https://github.com/feldwerk/docs.git', 'default_branch' => 'trunk', 'token' => $this->github->tokens[1], 'expires_at' => $run['repositories'][0]['expires_at']],
        ]);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/access_tokens') && $request['repository_ids'] === [700_000_001]
        && $request['permissions'] === ['contents' => 'write', 'pull_requests' => 'write', 'checks' => 'read', 'actions' => 'read', 'metadata' => 'read']);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/access_tokens') && $request['repository_ids'] === [700_000_012, 700_000_011]
        && $request['permissions'] === ['contents' => 'read', 'metadata' => 'read']);

    // a repo removed since is left out
    $this->api->update(['removed_at' => now()]);
    AgentWorld::run($agent, $this->project, 'review');
    expect($this->postJson('/api/runner/claim', [], AgentWorld::headers($token))->assertOk()->json('run.repositories.*.full_name'))->toBe(['feldwerk/docs']);
});

it('hands a run without other repos none, and one whose reading token fails without them', function () {
    $link = FakeGitHub::link($this->project);
    $agent = AgentWorld::agent([$this->project]);
    [, $token] = AgentWorld::runner();
    AgentWorld::run($agent, $this->project, 'task');

    expect($this->postJson('/api/runner/claim', [], AgentWorld::headers($token))->assertOk()->json('run'))->not->toHaveKey('repositories')
        ->and($this->github->issued)->toHaveCount(1);

    // GitHub gives no token for the repo to read: the run goes on, the failure is reported
    Exceptions::fake();
    $link->update(['read_repository_ids' => [$this->docs->id]]);
    AgentWorld::run($agent, $this->project, 'review');
    $this->github->unreachable = [700_000_011];
    $run = $this->postJson('/api/runner/claim', [], AgentWorld::headers($token))->assertOk()->json('run');
    expect($run['type'])->toBe('review')->and($run)->not->toHaveKey('repositories');
    Exceptions::assertReportedCount(1);
});

it('keeps the released state when only the repos to read change', function () {
    $link = FakeGitHub::link($this->project);
    $link->forceFill(['release_mode' => 'tags', 'release_tag_patterns' => TagPatterns::DEFAULT, 'released_sha' => str_repeat('a', 40), 'released_name' => 'v0.4.0', 'released_previous_sha' => str_repeat('b', 40)])->save();
    Queue::fake();
    $this->actingAs(User::factory()->admin()->create(), 'web');

    $this->putJson('/api/v1/projects/WEB/repository', ['repository_id' => 'feldwerk/website', 'read_repository_ids' => ['feldwerk/docs']])->assertOk()
        ->assertJsonPath('data.read_repositories.0.full_name', 'feldwerk/docs')
        ->assertJsonPath('data.release.released_sha', str_repeat('a', 40))
        ->assertJsonPath('data.release.released_name', 'v0.4.0');
    expect($link->fresh()->released_previous_sha)->toBe(str_repeat('b', 40));
});
