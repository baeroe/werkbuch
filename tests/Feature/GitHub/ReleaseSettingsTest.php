<?php

use App\Access\ProjectRole;
use App\Actions\GitHub\LinkRepository;
use App\Domain\Catalog\Tone;
use App\Domain\Releases\TagPatterns;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Jobs\SyncReleaseTicketsJob;
use App\Models\GitHubRepository;
use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeGitHub;

/*
 * The setting of release tickets at the repo of a project (WEBU-101, spec `2026-12-03-release-tickets-design.md` 5.1,
 * 7, A815): off by default, tags with patterns or a release branch, keys not sent keep their value, another repo is off,
 * the label „Release“.
 */

beforeEach(function () {
    // the sync after saving is ReleaseTicketsTest's
    Queue::fake([SyncReleaseTicketsJob::class]);
    $this->github = FakeGitHub::connected();
    $this->admin = User::factory()->admin()->create();
    $this->project = Project::factory()->identifier('WEB')->create();
    $this->put = fn (array $input) => $this->putJson('/api/v1/projects/WEB/repository', ['repository_id' => 'feldwerk/website', ...$input]);
    $this->refuses = function (array $input, array $errors): void {
        expect(fn () => LinkRepository::run(Actor::system($this->admin, 'test'), 'WEB', ['repository_id' => 'feldwerk/website', ...$input]))
            ->toThrow(fn (ValidationException $e) => expect($e->errors())->toBe($errors));
    };
});

it('starts off and keeps the setting for an old call with only the repo and the base branch', function () {
    $this->actingAs($this->admin, 'web');

    ($this->put)([])->assertOk()->assertJsonPath('data.release', [
        'mode' => 'off', 'tag_patterns' => TagPatterns::DEFAULT, 'branch' => null, 'prepare' => 'tag', 'label_id' => null, 'released_sha' => null,
        'released_name' => null, 'open_item_id' => null, 'last_item_id' => null, 'synced_at' => null, 'error' => null,
    ]);
    expect(Label::query()->exists())->toBeFalse();

    ($this->put)(['release' => ['mode' => 'tags']])->assertOk()
        ->assertJsonPath('data.release.mode', 'tags')
        ->assertJsonPath('data.release.tag_patterns', TagPatterns::DEFAULT);
    $label = Label::query()->sole();
    expect([$label->name, $label->color])->toBe(['Release', Tone::Ochre])
        ->and(eventsOf(EventType::LabelCreated, $label))->toHaveCount(1)
        ->and(eventsOf(EventType::ProjectRepositoryChanged)->last()->changes)->toBe([
            'release_mode' => ['old' => 'off', 'new' => 'tags'],
            'release_tag_patterns' => ['old' => null, 'new' => TagPatterns::DEFAULT],
        ]);

    // the old call of the settings and the agents changes nothing of the release tickets
    $this->putJson('/api/v1/projects/WEB/repository', ['repository_id' => 'feldwerk/website', 'base_branch' => 'main'])->assertOk()
        ->assertJsonPath('data.release.mode', 'tags')
        ->assertJsonPath('data.release.label_id', $label->id);
    expect(eventsOf(EventType::ProjectRepositoryChanged))->toHaveCount(2);

    $this->getJson('/api/v1/projects/WEB/repository')->assertOk()->assertJsonPath('data.release.mode', 'tags');
});

it('keeps the released state when only the preparation of a release changes, and refuses an unknown one (WEBU-264)', function () {
    $link = FakeGitHub::link($this->project);
    $link->forceFill(['release_mode' => 'tags', 'release_tag_patterns' => TagPatterns::DEFAULT, 'released_sha' => str_repeat('a', 40), 'released_name' => 'v0.4.0'])->save();
    $this->actingAs($this->admin, 'web');

    ($this->put)(['release' => ['prepare' => 'pull_request']])->assertOk()
        ->assertJsonPath('data.release.prepare', 'pull_request')
        ->assertJsonPath('data.release.released_name', 'v0.4.0');
    expect(eventsOf(EventType::ProjectRepositoryChanged)->last()->changes)->toBe(['release_prepare' => ['old' => 'tag', 'new' => 'pull_request']]);

    ($this->refuses)(['release' => ['mode' => 'tags', 'prepare' => 'merge']], ['release.prepare' => [__('field.release_prepare.invalid')]]);
});

it('keeps keys not sent, forgets the released state on a change and everything on off', function () {
    $link = FakeGitHub::link($this->project);
    $open = WorkItem::factory()->for($this->project)->create();
    $last = WorkItem::factory()->for($this->project)->create();
    $state = ['released_sha' => str_repeat('a', 40), 'released_name' => 'v0.4.0', 'released_previous_sha' => str_repeat('b', 40),
        'release_open_item_id' => $open->id, 'release_last_item_id' => $last->id, 'release_synced_at' => now(), 'release_error' => null];
    $link->forceFill(['release_mode' => 'tags', 'release_tag_patterns' => ['v{major}.{minor}.{patch}'], ...$state])->save();
    $act = fn (array $release, string $branch = 'main') => LinkRepository::run(Actor::system($this->admin, 'test'), $this->project, ['repository_id' => 'feldwerk/website', 'base_branch' => $branch, 'release' => $release]);

    // the same setting again: the state stays, only the missing label is taken
    $same = $act(['mode' => 'tags']);
    expect($same?->released_sha)->toBe(str_repeat('a', 40))
        ->and($same?->release_label_id)->toBe(Label::query()->sole()->id)
        ->and(eventsOf(EventType::ProjectRepositoryChanged))->toHaveCount(0);

    // another pattern: no release, the open ticket stays
    $changed = $act(['tag_patterns' => [' v{major}.{minor}.{patch} ', 'v{major}.{minor}.{patch}', 'v{major}.{minor}.{patch}-rc.{n}']]);
    expect($changed?->release_tag_patterns)->toBe(['v{major}.{minor}.{patch}', 'v{major}.{minor}.{patch}-rc.{n}'])
        ->and([$changed?->release_mode, $changed?->released_sha, $changed?->released_name, $changed?->released_previous_sha, $changed?->release_last_item_id])->toBe(['tags', null, null, null, null])
        ->and($changed?->release_open_item_id)->toBe($open->id);

    // another base branch as well
    $changed->forceFill(['released_sha' => str_repeat('c', 40)])->save();
    expect($act([], 'develop')?->released_sha)->toBeNull();

    // branches: the patterns stay saved for later, the branch comes with the mode
    $branches = $act(['mode' => 'branches', 'branch' => ' main '], 'develop');
    expect([$branches?->release_mode, $branches?->release_branch, $branches?->release_tag_patterns])->toBe(['branches', 'main', ['v{major}.{minor}.{patch}', 'v{major}.{minor}.{patch}-rc.{n}']]);

    // off forgets the state and the open ticket, keeps the setting for switching on again
    $branches->forceFill($state)->save();
    $off = $act(['mode' => 'off'], 'develop');
    expect([$off?->release_mode, $off?->release_branch, $off?->release_label_id, $off?->released_sha, $off?->release_open_item_id, $off?->release_synced_at])
        ->toBe(['off', 'main', null, null, null, null]);

    // tags again with the patterns saved
    expect($act(['mode' => 'tags'], 'develop')?->release_tag_patterns)->toBe(['v{major}.{minor}.{patch}', 'v{major}.{minor}.{patch}-rc.{n}']);
});

it('switches release tickets off for another repo and when the repo goes', function () {
    GitHubRepository::factory()->create(['github_id' => 700_000_002, 'full_name' => 'feldwerk/app', 'installation_id' => GitHubRepository::query()->sole()->installation_id]);
    FakeGitHub::link($this->project)->forceFill(['release_mode' => 'branches', 'release_branch' => 'production', 'released_sha' => str_repeat('a', 40)])->save();
    $act = fn (array $input) => LinkRepository::run(Actor::system($this->admin, 'test'), $this->project, $input);

    $other = $act(['repository_id' => 'feldwerk/app']);
    expect([$other?->release_mode, $other?->release_branch, $other?->released_sha])->toBe(['off', null, null])
        ->and(eventsOf(EventType::ProjectRepositoryChanged)->last()->changes)->toMatchArray([
            'release_mode' => ['old' => 'branches', 'new' => 'off'],
            'release_branch' => ['old' => 'production', 'new' => null],
        ]);

    // another repo switched on in the same call
    $act(['repository_id' => 'feldwerk/website', 'release' => ['mode' => 'branches', 'branch' => 'production']]);
    expect($act(['repository_id' => null]))->toBeNull()
        ->and(eventsOf(EventType::ProjectRepositoryChanged)->last()->changes['release_mode'])->toBe(['old' => 'branches', 'new' => 'off']);
});

it('takes the label of the link, else the one called Release, and takes it again after it was deleted', function () {
    $existing = Label::factory()->create(['name' => 'Release']);
    $link = LinkRepository::run(Actor::system($this->admin, 'test'), $this->project, ['repository_id' => 'feldwerk/website', 'release' => ['mode' => 'tags']]);
    expect($link?->release_label_id)->toBe($existing->id)
        ->and(eventsOf(EventType::LabelCreated))->toHaveCount(0);

    // renamed: still the one
    $existing->update(['name' => 'Shipped']);
    expect(LinkRepository::run(Actor::system($this->admin, 'test'), $this->project, ['repository_id' => 'feldwerk/website'])?->release_label_id)->toBe($existing->id);

    $existing->delete();
    expect($link->fresh()?->release_label_id)->toBeNull();
    $again = LinkRepository::run(Actor::system($this->admin, 'test'), $this->project, ['repository_id' => 'feldwerk/website']);
    expect(Label::query()->sole()->name)->toBe('Release')
        ->and($again?->release_label_id)->toBe(Label::query()->sole()->id);
});

it('refuses a setting it cannot use, all errors in one 422', function () {
    ($this->refuses)(['release' => 'tags'], ['release' => [__('field.release.invalid')]]);
    $patterns = __('field.release_tag_patterns.invalid', ['max' => TagPatterns::MAX]);
    ($this->refuses)(['release' => ['mode' => 'nightly', 'tag_patterns' => [], 'branch' => 'a..b']], [
        'release.mode' => [__('field.release_mode.invalid')],
        'release.tag_patterns' => [$patterns],
        'release.branch' => [__('field.base_branch.invalid')],
    ]);
    $tooMany = array_map(fn (int $n) => "v{major}.$n", range(1, TagPatterns::MAX + 1));
    foreach ([$tooMany, ['v1.0.0'], ['v{version}'], ['a' => 'v{major}'], 'v{major}', [42]] as $sent) {
        ($this->refuses)(['release' => ['mode' => 'tags', 'tag_patterns' => $sent]], ['release.tag_patterns' => [$patterns]]);
    }
    ($this->refuses)(['release' => ['mode' => 'branches']], ['release.branch' => [__('field.release_branch.required')]]);
    ($this->refuses)(['release' => ['mode' => 'branches', 'branch' => '']], ['release.branch' => [__('field.release_branch.required')]]);
    ($this->refuses)(['release' => ['mode' => 'branches', 'branch' => ['main']]], ['release.branch' => [__('field.base_branch.invalid')]]);
    ($this->refuses)(['base_branch' => 'develop', 'release' => ['mode' => 'branches', 'branch' => 'develop']], ['release.branch' => [__('field.release_branch.base')]]);

    // ten patterns are fine, `null` is the default
    $ten = array_slice($tooMany, 0, TagPatterns::MAX);
    expect(LinkRepository::run(Actor::system($this->admin, 'test'), 'WEB', ['repository_id' => 'feldwerk/website', 'release' => ['mode' => 'tags', 'tag_patterns' => $ten]])?->release_tag_patterns)->toBe($ten)
        ->and(LinkRepository::run(Actor::system($this->admin, 'test'), 'WEB', ['repository_id' => 'feldwerk/website', 'release' => ['tag_patterns' => null]])?->release_tag_patterns)->toBe(TagPatterns::DEFAULT);

    // a base branch moved onto the release branch is refused as well
    LinkRepository::run(Actor::system($this->admin, 'test'), 'WEB', ['repository_id' => 'feldwerk/website', 'release' => ['mode' => 'branches', 'branch' => 'production']]);
    ($this->refuses)(['base_branch' => 'production'], ['release.branch' => [__('field.release_branch.base')]]);
});

it('answers 422 over REST and lets only admins of the project change it', function () {
    $this->actingAs($this->admin, 'web');
    ($this->put)(['release' => ['mode' => 'branches']])->assertUnprocessable()
        ->assertJsonPath('errors', ['release.branch' => [__('field.release_branch.required')]]);

    $member = memberOf($this->project, ProjectRole::Member);
    expect(fn () => LinkRepository::run(Actor::system($member, 'test'), 'WEB', ['repository_id' => 'feldwerk/website', 'release' => ['mode' => 'tags']]))
        ->toThrow(fn (Problem $e) => expect($e->getStatusCode())->toBe(403))
        ->and(ProjectRepository::query()->exists())->toBeFalse();
});
