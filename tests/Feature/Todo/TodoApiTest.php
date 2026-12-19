<?php

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\Agents\PauseThread;
use App\Actions\Comments\AddComment;
use App\Domain\Agents\AgentRole;
use App\Domain\Agents\Pause;
use App\Mcp\Support\Output;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use Tests\Support\AgentWorld;
use Tests\Support\Mcp\McpClient;

/*
 * „Zu tun“ over REST and MCP (WEBU-248, spec Zu tun 7.1, 7.4): open questions to the reader, then open items an agent of
 * theirs gave back, each oldest first. WEB (private) with Mara as its admin and Lene as a member; Kira is Mara's agent.
 */

$world = function (): array {
    $mara = User::factory()->create(['name' => 'Mara', 'handle' => 'mara']);
    $web = Project::factory()->identifier('WEB')->private()->member($mara, ProjectRole::Admin)->create(['lead_id' => $mara->id]);
    $lene = memberOf($web, ProjectRole::Member, ['name' => 'Lene', 'handle' => 'lene']);
    $kira = User::factory()->bot($mara)->create(['name' => 'Kira', 'handle' => 'kira']);
    app(RoleAssignments::class)->setProjectRole($kira, $web, ProjectRole::Member);

    return [$web, $mara, $lene, $kira];
};

// an item of the agent whose strand it holds for its person, with the comment werkbuch writes
$returned = function (Project $project, User $bot, string $said): WorkItem {
    $item = WorkItem::factory()->for($project)->create(['assignee_id' => $bot->id]);
    $thread = AgentThread::factory()->create(['bot_id' => $bot->id, 'work_item_id' => $item->id]);
    PauseThread::run(Actor::agent($bot), $thread, Pause::Person, $said);

    return $item->refresh();
};

it('lists the open questions and then the returned items of the reader, each oldest first', function () use ($world, $returned) {
    [$web, $mara, $lene, $kira] = $world();

    $this->travelTo('2026-12-18 09:00');
    $old = $returned($web, $kira, 'Die CI ist **rot**.');
    $this->travelTo('2026-12-18 10:00');
    $late = Question::factory()->create(['work_item_id' => WorkItem::factory()->for($web)->create(['title' => 'Release 0.4'])->id, 'asked_by' => $lene->id, 'addressee_id' => $mara->id, 'summary' => 'Freigeben?']);
    $this->travelTo('2026-12-18 11:00');
    $new = $returned($web, $kira, 'Zweimal unfertig.');
    // a person pushes a fix to the PR of the strand held first (HandleAgentPullRequest writes the paused strand)
    $this->travelTo('2026-12-18 12:00');
    AgentThread::query()->where('work_item_id', $old->id)->sole()->forceFill(['head_sha' => str_repeat('c', 40)])->save();
    $this->travelBack();
    $early = Question::factory()->create(['work_item_id' => $old->id, 'asked_by' => $lene->id, 'addressee_id' => $mara->id, 'input' => ['kind' => 'text', 'label' => 'Domain'], 'options' => null, 'created_at' => '2026-12-18 08:00']);

    $this->withToken(apiToken($mara, ['read']))->getJson('/api/v1/todo')->assertOk()
        ->assertJsonCount(4, 'data')
        ->assertJsonPath('data.*.kind', ['question', 'question', 'returned', 'returned'])
        ->assertJsonPath('data.0.question.id', $early->id)
        ->assertJsonPath('data.0.question.input', ['kind' => 'text', 'label' => 'Domain'])
        ->assertJsonPath('data.0.question.options', [])
        ->assertJsonPath('data.1.question.id', $late->id)
        ->assertJsonPath('data.1.item.title', 'Release 0.4')
        ->assertJsonPath('data.1.question.summary', 'Freigeben?')
        ->assertJsonPath('data.1.reason', null)
        ->assertJsonPath('data.2.item', ['id' => $old->id, 'key' => $old->key, 'title' => $old->title])
        ->assertJsonPath('data.2.project', ['id' => $web->id, 'identifier' => 'WEB', 'name' => $web->name])
        ->assertJsonPath('data.2.question', null)
        ->assertJsonPath('data.2.reason', 'Die CI ist **rot**.')
        ->assertJsonPath('data.2.reason_json.type', 'doc')
        ->assertJsonPath('data.1.reason_json', null)
        ->assertJsonPath('data.2.since', '2026-12-18T09:00:00.000000Z')
        ->assertJsonPath('data.3.item.key', $new->key)
        ->assertJsonPath('data.3.since', '2026-12-18T11:00:00.000000Z');

    // the other people of the project have nothing to do
    $this->actingAs($lene)->getJson('/api/v1/todo')->assertOk()->assertJsonPath('data', []);
});

it('shows the last comment of the agent as the reason, and none without one', function () use ($world) {
    [$web, $mara, , $kira] = $world();
    $item = WorkItem::factory()->for($web)->create(['assignee_id' => $kira->id]);
    AddComment::run(Actor::agent($kira), $item, ['body' => 'Ich fange an.']);
    AgentThread::factory()->create(['bot_id' => $kira->id, 'work_item_id' => $item->id, 'status' => AgentThread::PAUSED, 'pause_reason' => PauseThread::REASON, 'pause_kind' => 'person']);
    $item->update(['assignee_id' => $mara->id]);
    $quiet = WorkItem::factory()->for($web)->create(['assignee_id' => $mara->id]);
    AgentThread::factory()->create(['bot_id' => $kira->id, 'work_item_id' => $quiet->id, 'status' => AgentThread::PAUSED, 'pause_reason' => PauseThread::REASON, 'pause_kind' => 'person']);

    $this->actingAs($mara)->getJson('/api/v1/todo')->assertOk()
        ->assertJsonPath('data.*.item.id', [$item->id, $quiet->id])
        ->assertJsonPath('data.*.reason', ['Ich fange an.', null]);
});

it('leaves out what the reader need not act on', function () use ($world, $returned) {
    [$web, $mara, $lene, $kira] = $world();
    $item = WorkItem::factory()->for($web)->create();
    foreach ([Question::ANSWERED, Question::WITHDRAWN] as $state) {
        Question::factory()->create(['work_item_id' => $item->id, 'addressee_id' => $mara->id, 'state' => $state]);
    }
    Question::factory()->create(['work_item_id' => $item->id, 'addressee_id' => $lene->id]);

    // a strand waiting for the answer to its question (WEBU-246), one still open
    $waits = WorkItem::factory()->for($web)->create(['assignee_id' => $mara->id]);
    AgentThread::factory()->create(['bot_id' => $kira->id, 'work_item_id' => $waits->id, 'status' => AgentThread::PAUSED, 'pause_reason' => 'question']);
    $open = WorkItem::factory()->for($web)->create(['assignee_id' => $mara->id]);
    AgentThread::factory()->create(['bot_id' => $kira->id, 'work_item_id' => $open->id]);

    // Mara takes over the item of her agent (FollowEvent pauses it as left), or gets one a person stopped
    foreach ([Pause::Left, Pause::Stopped] as $how) {
        $held = WorkItem::factory()->for($web)->create(['assignee_id' => $kira->id]);
        AddComment::run(Actor::agent($kira), $held, ['body' => 'Ich fange an.']);
        PauseThread::run(Actor::agent($kira), AgentThread::factory()->create(['bot_id' => $kira->id, 'work_item_id' => $held->id]), $how);
        $held->update(['assignee_id' => $mara->id]);
    }

    // returned, then given to Lene, or closed
    $passed = $returned($web, $kira, 'Bitte übernehmen.');
    $passed->update(['assignee_id' => $lene->id]);
    $done = $returned($web, $kira, 'Fertig?');
    $done->update(['closed_at' => now()]);

    $this->actingAs($mara)->getJson('/api/v1/todo')->assertOk()->assertJsonPath('data', []);
});

it('leaves returned items to the manager while there is one: they show again without it (WEBU-257)', function () use ($world, $returned) {
    [$web, $mara, $lene, $kira] = $world();
    $item = $returned($web, $kira, 'Die CI ist rot.');
    $question = Question::factory()->create(['work_item_id' => $item->id, 'asked_by' => $lene->id, 'addressee_id' => $mara->id]);
    $klaus = AgentWorld::agent([$web], ['role' => AgentRole::Manager], 'Klaus');

    $this->actingAs($mara)->getJson('/api/v1/todo')->assertOk()->assertJsonPath('data.*.kind', ['question'])->assertJsonPath('data.0.question.id', $question->id);

    $klaus->forceFill(['disabled_at' => now()])->save();
    $this->actingAs($mara)->getJson('/api/v1/todo')->assertOk()->assertJsonPath('data.*.kind', ['question', 'returned'])->assertJsonPath('data.1.item.key', $item->key);
});

it('leaves out projects the reader no longer sees and archived ones', function () use ($world, $returned) {
    [$web, $mara, $lene, $kira] = $world();
    $ops = Project::factory()->identifier('OPS')->private()->member($lene, ProjectRole::Admin)->member($mara, ProjectRole::Member)->create();
    app(RoleAssignments::class)->setProjectRole($kira, $ops, ProjectRole::Member);
    Question::factory()->create(['work_item_id' => WorkItem::factory()->for($ops)->create()->id, 'addressee_id' => $mara->id]);
    $returned($ops, $kira, 'Hängt.');
    Question::factory()->create(['work_item_id' => WorkItem::factory()->for($web)->create()->id, 'addressee_id' => $mara->id]);
    $returned($web, $kira, 'Hängt auch.');

    $this->actingAs($mara)->getJson('/api/v1/todo')->assertOk()->assertJsonPath('data.*.project.identifier', ['OPS', 'WEB', 'OPS', 'WEB']);

    app(RoleAssignments::class)->removeFromProject($mara, $ops);
    $web->update(['archived_at' => now()]);

    $this->actingAs($mara)->getJson('/api/v1/todo')->assertOk()->assertJsonPath('data', []);
});

it('gives a bot an empty list', function () use ($world) {
    [$web, , , $kira] = $world();
    // even an item of its own a person gave it back to look at
    Question::factory()->create(['work_item_id' => WorkItem::factory()->for($web)->create()->id, 'addressee_id' => $kira->id]);

    $this->withToken(apiToken($kira, ['read']))->getJson('/api/v1/todo')->assertOk()->assertJsonPath('data', []);
});

it('answers the same over MCP', function () use ($world, $returned) {
    [$web, $mara, $lene, $kira] = $world();
    $question = Question::factory()->create(['work_item_id' => WorkItem::factory()->for($web)->create()->id, 'asked_by' => $lene->id, 'addressee_id' => $mara->id]);
    $returned($web, $kira, 'Die CI ist rot.');
    $token = apiToken($mara, ['read', 'mcp']);

    $rest = $this->withToken($token)->getJson('/api/v1/todo')->assertOk()->json();
    $result = McpClient::for($this, $token)->call('todo', ['action' => 'list']);

    expect($result['isError'])->toBeFalse()
        ->and($result['structuredContent'])->toBe(Output::markdown($rest))
        ->and($result['structuredContent']['data'][0]['question']['id'])->toBe($question->id)
        ->and($result['structuredContent']['data'][1]['kind'])->toBe('returned');
});
