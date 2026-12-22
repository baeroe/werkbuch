<?php

use App\Domain\Agents\Contract;
use App\Domain\Agents\RunType;
use App\Enums\Locale;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemLinkCheck;
use App\Support\AgentRules;
use App\Support\RunPrompts;
use Tests\Support\AgentWorld;
use Tests\Support\Mcp\McpClient;

/*
 * The job of a run is cause and situation (spec Agenten 9.4): a line why it woke, the hard facts of the ticket, the
 * states it may set and the one call that reads the ticket word for word (A770: an agent that called `work-items` with
 * `key` instead of `item` got a 422 and worked from the title alone). The text of the item stays out of the prompt;
 * the contract says to read it first. The contract comes in the variant that fits the run (A827).
 */

beforeEach(function () {
    $this->project = Project::factory()->create(['identifier' => 'WEBU']);
    $this->kira = AgentWorld::agent([$this->project]);
});

/** The prompts of a run of Kira of this kind at the item. */
$prompts = fn (?WorkItem $item, string $type = 'task', array $more = []) => RunPrompts::for(AgentRun::factory()->step($type)->create([
    'bot_id' => test()->kira->id, 'project_id' => test()->project->id, 'work_item_id' => $item?->id, ...$more,
]));

$review = ['pr_number' => 3, 'head_sha' => 'abcdef1234567890abcdef1234567890abcdef12'];

it('names the one call that reads the ticket, word for word, to every kind of run at an item, and no other', function (string $type, array $more) use ($prompts) {
    $item = WorkItem::factory()->for($this->project)->create(['description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Secret plan']]]]]]);

    $prompt = $prompts($item, $type, $more)['prompt'];
    expect($prompt)->toContain("Read: `werkbuch-run` → `work-items` `{\"action\": \"get\", \"item\": \"{$item->key}\", \"include\": [\"relations\", \"attachments\", \"links\"]}`")
        ->and(substr_count($prompt, '{"action"'))->toBe(1)
        // the text of the item stays out: the agent reads it
        ->and($prompt)->not->toContain('Secret plan')->toContain("Ticket: {$item->key} · {$item->state->name}")->toEndWith(RunPrompts::DATA);
})->with([
    'task' => ['task', []],
    'correction' => ['correction', ['context' => ['findings' => 'No test.']]],
    'conflict' => ['conflict', []],
    'review' => ['review', $review],
    'comment' => ['comment', ['context' => ['author' => 'Mara', 'question' => 'Why?']]],
]);

it('names no call for a run without an item', function () use ($prompts, $review) {
    expect($prompts(null, 'review', $review)['prompt'])->not->toContain('Read:')->toContain('Ticket: none, the pull request names no ticket of the project');
});

it('names a call the tool of werkbuch-run answers with the token of the run', function () {
    $item = WorkItem::factory()->for($this->project)->create();
    $run = AgentRun::factory()->step('task')->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id]);
    preg_match('/`(\{"action"[^`]+\})`/', RunPrompts::for($run)['prompt'], $call);

    $answer = McpClient::for($this, AgentWorld::token($run))->call('work-items', json_decode($call[1], true, flags: JSON_THROW_ON_ERROR));
    expect($answer['isError'])->toBeFalse(json_encode($answer))->and($answer['structuredContent']['data']['key'])->toBe($item->key);
});

/** What the cause red CI adds: a cause outside the pull request needs no commit (WEBU-238). */
$ciAgain = ' If the cause lies outside it (checkout, a runner gone, a timeout), start the failed jobs again with `manage-projects` `rerun-failed-jobs`, never with an empty commit; an answer `queued` means werkbuch starts them once their run finished: end the session, a red new attempt wakes you. A workflow by hand (`workflow_dispatch`) only a person starts: ask them.';

it('tells the cause of the run in one line', function (string $type, array $causes, string $line) use ($prompts) {
    $thread = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'base_branch' => 'main', 'pr_number' => 7]);

    expect($prompts(WorkItem::query()->findOrFail($thread->work_item_id), $type, ['thread_id' => $thread->id, 'causes' => $causes])['prompt'])->toStartWith("Cause: {$line}\n");
})->with([
    'assigned' => ['task', [['kind' => 'assigned']], 'The ticket is yours and ready to start.'],
    'comment' => ['comment', [['kind' => 'comment', 'comment_ids' => []]], 'A person wrote you a comment.'],
    'retry' => ['task', [['kind' => 'assigned'], ['kind' => 'retry', 'run_id' => 'x']], 'The ticket is yours and ready to start. A person started the last run again.'],
    'ci' => ['correction', [['kind' => 'pull_request', 'reason' => 'ci', 'pr_number' => 7, 'head_sha' => '26380d9aaaa']], 'CI is red at the pull request #7 (commit 26380d9).'.$ciAgain],
    'review' => ['correction', [['kind' => 'pull_request', 'reason' => 'review', 'pr_number' => 7, 'head_sha' => null]], 'Review findings on the pull request #7.'],
    'conflict' => ['conflict', [['kind' => 'pull_request', 'reason' => 'conflict', 'pr_number' => 7, 'head_sha' => null]], 'The pull request #7 has conflicts with its base branch `main`: merge the base into your branch (no rebase), resolve them and push.'],
    'comments' => ['correction', [['kind' => 'pull_request', 'reason' => 'comments', 'pr_number' => null, 'head_sha' => null]], 'Comments of people at the ticket of the pull request #7.'],
    'other reason' => ['correction', [['kind' => 'pull_request', 'reason' => 'guard', 'pr_number' => 7, 'head_sha' => null]], 'The pull request #7 needs you (`guard`).'],
    'other kind' => ['task', [['kind' => 'unfinished', 'reason' => 'later']], 'werkbuch woke you (`unfinished`).'],
    'epic' => ['task', [['kind' => 'epic', 'keys' => ['WEBU-3']]], 'Children of your epic changed (WEBU-3): read their proof and latest comments first, what they did decides the next step.'],
    'epic of before' => ['task', [['kind' => 'epic', 'keys' => []]], 'You lead this epic now: read it and its children and plan the next step.'],
    'unfinished epic' => ['task', [['kind' => 'unfinished', 'reason' => 'epic']], 'Your last session at the epic ended without it being clear how it goes on: a child can begin and none is at work, or every child is closed and the epic is neither on `review` nor closed. Start the next child, set the epic to `review`, or say why it waits.'],
    'unblocked' => ['task', [['kind' => 'unblocked', 'keys' => ['WEBU-3', 'WEBU-4']]], 'What your ticket waited for is done (WEBU-3, WEBU-4): go on.'],
    'unfinished without a PR' => ['task', [['kind' => 'unfinished', 'reason' => 'no_pr']], 'Your last session ended without a pull request, though it left commits: open it, or say on the ticket why there is none.'],
    'unfinished' => ['task', [['kind' => 'unfinished', 'reason' => 'open']], 'Your last session ended without a state that says how the ticket goes on: finish the work and set the state (`review` with a pull request, `blocked`, `merged` or another state you may set).'],
    'the same twice' => ['correction', [['kind' => 'pull_request', 'reason' => 'ci', 'pr_number' => 7, 'head_sha' => null], ['kind' => 'pull_request', 'reason' => 'ci', 'pr_number' => 7, 'head_sha' => null]], 'CI is red at the pull request #7.'.$ciAgain],
]);

it('names the pull request, a draft and the comments of people since the last session of the strand', function () use ($prompts) {
    $thread = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'pr_number' => 9, 'pr_draft' => true]);
    $item = WorkItem::query()->findOrFail($thread->work_item_id);
    $run = fn () => $prompts($item, 'task', ['thread_id' => $thread->id])['prompt'];
    expect($run())->toContain("Ticket: {$item->key} · {$item->state->name} · pull request #9 (draft)\n")->not->toContain('new comment');

    AgentRun::factory()->step('task')->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id, 'thread_id' => $thread->id, 'finished_at' => now()->subHour()]);
    Comment::factory()->for($item, 'workItem')->create(['created_at' => now()->subHours(2)]);
    Comment::factory()->for($item, 'workItem')->create(['author_id' => $this->kira->id]);
    Comment::factory()->for($item, 'workItem')->create();
    expect($run())->toContain('pull request #9 (draft) · 1 new comment since your last session');

    Comment::factory()->for($item, 'workItem')->create();
    expect($run())->toContain('· 2 new comments since your last session');
    Organization::current()->update(['locale' => 'de']);
    expect($run())->toContain('Pull Request #9 (Entwurf) · 2 neue Kommentare seit deiner letzten Session');
    Comment::query()->where('author_id', '!=', $this->kira->id)->latest('id')->first()?->delete();
    expect($run())->toContain('· 1 neuer Kommentar seit deiner letzten Session');
});

it('names the states an agent may set: those of the steps with their step, then the start state and the ticked ones', function () use ($prompts) {
    $workflow = Workflow::default();
    $states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => ['working' => $states['In Progress'], 'review' => $states['Pending'], 'merged' => $states['Done']],
        'agent_extra_states' => [$states['Cancelled']]])->save();

    expect($prompts(WorkItem::factory()->for($this->project)->create())['prompt'])
        ->toContain("\nStates: `working` In Progress · `review` Pending · `merged` Done · Backlog · Cancelled\n")
        ->and($prompts(WorkItem::factory()->for($this->project)->create(), 'review', ['pr_number' => 3, 'head_sha' => 'abc'])['prompt'])->not->toContain('States:');
});

it('picks the contract that fits the run: repo, step blocked, light, review', function () use ($prompts) {
    $workflow = Workflow::default();
    $states = $workflow->states->pluck('id', 'name');
    $item = WorkItem::factory()->for($this->project)->create();
    $repo = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id, 'repository_github_id' => 700_000_001, 'branch' => 'agent/x']);
    $system = fn (string $type, array $more = []) => $prompts($item, $type, $more)['system_prompt'];

    expect($system('task'))->toContain(Contract::for(RunType::Work, name: 'Kira', repo: false, blocked: false))
        ->and($system('task', ['thread_id' => $repo->id]))->toContain(Contract::for(RunType::Work, name: 'Kira', blocked: false))
        ->and($prompts($item, 'task', ['thread_id' => $repo->id])['prompt'])->toContain('Work on the branch `agent/x` (from the base branch `main`).')
        ->and($system('comment', ['thread_id' => $repo->id]))->toContain(Contract::for(RunType::Work, name: 'Kira', blocked: false, light: true))
        ->and($prompts($item, 'comment', ['thread_id' => $repo->id])['prompt'])->not->toContain('Work on the branch')
        ->and($system('review', ['pr_number' => 3, 'head_sha' => 'abc']))->toContain(Contract::for(RunType::Review, name: 'Kira'));

    $workflow->forceFill(['agent_states' => [...$workflow->agentStates(), 'blocked' => $states['Pending']]])->save();
    expect($system('task'))->toContain(Contract::for(RunType::Work, name: 'Kira', repo: false));
});

it('leaves reading the ticket to the contract and the job in every standard of the rules', function (RunType $type, Locale $locale) {
    // one way to read the ticket: the call of the job, never calls of their own (A770)
    expect(AgentRules::standard($type, $locale))->not->toContain('werkbuch-run')->not->toContain('"action"')->not->toContain('lean');
})->with(array_map(RunType::from(...), RunType::VALUES))->with(Locale::cases());

it('words contract, rules and job in the language of the organization with the call unchanged', function (string $type) use ($prompts, $review) {
    $item = WorkItem::factory()->for($this->project)->create();
    $en = $prompts($item, $type, $review)['prompt'];
    Organization::current()->update(['locale' => 'de']);
    $de = $prompts($item, $type, $review);

    expect($de['system_prompt'])->toContain(Contract::for(RunType::from($type === 'review' ? 'review' : 'work'), 'de', 'Kira', repo: false, blocked: false, light: in_array($type, ['review', 'comment'], true)))
        ->and($de['prompt'])->toContain('Anlass: ')->toContain('Lesen: ')->toContain(RunPrompts::data('de'))->not->toContain('Cause: ');
    preg_match_all('/`(\{"action"[^`]+\})`/', $en, $a);
    preg_match_all('/`(\{"action"[^`]+\})`/', $de['prompt'], $b);
    expect($b[1])->toBe($a[1])->toHaveCount(1);
})->with(['task', 'correction', 'conflict', 'review', 'comment']);

it('names the state of the CI of the pull request in the facts', function () use ($prompts) {
    $thread = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'repository_github_id' => 700_000_001, 'pr_number' => 9]);
    $item = WorkItem::query()->findOrFail($thread->work_item_id);
    $link = WorkItemLink::factory()->create(['work_item_id' => $item->id, 'number' => 9]);
    $facts = fn () => $prompts($item, 'task', ['thread_id' => $thread->id])['prompt'];
    $check = fn (string $status, ?string $conclusion, int $id) => WorkItemLinkCheck::query()->create(['work_item_link_id' => $link->id, 'check_run_id' => $id, 'name' => "t{$id}", 'status' => $status, 'conclusion' => $conclusion, 'head_sha' => $link->head_sha]);

    expect($facts())->toContain('pull request #9 · no CI yet');
    $check('in_progress', null, 1);
    expect($facts())->toContain('pull request #9 · CI running');
    $check('completed', 'failure', 2);
    expect($facts())->toContain('pull request #9 · CI red');
    WorkItemLinkCheck::query()->delete();
    $check('completed', 'success', 3);
    expect($facts())->toContain('pull request #9 · CI green');
    $check('completed', 'cancelled', 4);
    expect($facts())->toContain('pull request #9 · CI cancelled');
    Organization::current()->update(['locale' => 'de']);
    expect($facts())->toContain('Pull Request #9 · CI abgebrochen');
});

it('names two steps on one state together', function () use ($prompts) {
    $workflow = Workflow::default();
    $states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => ['working' => $states['In Progress'], 'review' => $states['Pending'], 'blocked' => $states['Pending'], 'merged' => $states['Done']]])->save();

    expect($prompts(WorkItem::factory()->for($this->project)->create())['prompt'])->toContain("\nStates: `working` In Progress · `review`/`blocked` Pending · `merged` Done · Backlog\n");
});

it('lists the children of an epic with state and assignee to work at it, titles as data (spec Agenten 9.4)', function () use ($prompts) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create();
    expect($prompts($epic, 'task', ['light' => true])['prompt'])->toContain("The children of the epic (key · state · assignee · title):\n\n```text\nnone yet\n```");

    $child = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => "Form\nwith a break", 'assignee_id' => $this->kira->id]);
    WorkItem::factory()->for($this->project)->childOf($epic)->create(['archived_at' => now()]);
    Organization::current()->update(['locale' => 'de']);
    expect($prompts($epic, 'task', ['light' => true])['prompt'])->toContain("Die Kinder des Epics (Key · Status · Assignee · Titel):\n\n```text\n- {$child->key} · {$child->state->name} · Kira · Form with a break\n```")
        ->and($prompts($child)['prompt'])->not->toContain('Kinder des Epics');
});

it('names its epic, the briefing and the tickets of the epic to work at a child, titles as data (WEBU-226)', function () use ($prompts, $review) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create();
    $child = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Form', 'assignee_id' => $this->kira->id]);
    $beside = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => "Mail\nwith a break"]);
    WorkItem::factory()->for($this->project)->childOf($epic)->create(['archived_at' => now()]);
    $list = "```text\n- {$child->key} · {$child->state->name} · Kira · Form\n- {$beside->key} · {$beside->state->name} · ";

    expect($prompts($child)['prompt'])->toContain("Your ticket is a child of the epic {$epic->key}. Before you begin, read the epic and the comments at your ticket: when an agent leads the epic, it leaves you a briefing there")
        ->toContain("The tickets of the epic, yours among them (key · state · assignee · title):\n\n{$list}nobody · Mail with a break\n```")
        ->not->toContain('The children of the epic (key')
        // the call that reads the ticket stays the only one spelled out (A770)
        ->and(substr_count($prompts($child)['prompt'], '{"action"'))->toBe(1)
        // a review reads the pull request, an item without an epic has none
        ->and($prompts($child, 'review', $review)['prompt'])->not->toContain('child of the epic')
        ->and($prompts(WorkItem::factory()->for($this->project)->create())['prompt'])->not->toContain('child of the epic');

    Organization::current()->update(['locale' => 'de']);
    expect($prompts($beside, 'comment', ['light' => true])['prompt'])->toContain("Dein Ticket ist ein Kind des Epics {$epic->key}. Lies vor dem Beginn das Epic")
        ->toContain("Die Tickets des Epics, deins darunter (Key · Status · Assignee · Titel):\n\n{$list}niemand · Mail with a break\n```");
});

it('names the time limit of every kind of run and when it ends, moved by a pause (WEBU-207)', function (string $type, int $minutes, string $end) use ($prompts, $review) {
    $more = [...($type === 'review' ? $review : []), 'started_at' => '2026-12-10 16:00:00', 'paused_seconds' => 300];

    expect($prompts(WorkItem::factory()->for($this->project)->create(), $type, $more)['prompt'])
        ->toContain("\nTime limit: {$minutes} minutes, until 2026-12-10 {$end} UTC. Then the runner stops the run, and what is not pushed or written to werkbuch by then is lost; after an outage werkbuch may move the end later. Plan your work by it and save in time; while there is time left, work as thoroughly as ever.\n");
})->with([
    'work' => ['task', 120, '18:05'],
    'light' => ['comment', 30, '16:35'],
    'review' => ['review', 20, '16:25'],
]);

it('words the time limit in German and counts it from now for a run not yet started', function () use ($prompts) {
    $this->travelTo('2026-12-10 09:30:00');
    Organization::current()->update(['locale' => 'de']);

    expect($prompts(WorkItem::factory()->for($this->project)->create())['prompt'])
        ->toContain("\nZeitlimit: 120 Minuten, bis 2026-12-10 11:30 UTC. Dann bricht der Runner den Auftrag ab, und was bis dahin nicht gepusht oder in werkbuch geschrieben ist, geht verloren; nach einer Störung kann werkbuch das Ende nach hinten schieben. Teil deine Arbeit danach ein und sichere rechtzeitig; solange Zeit bleibt, arbeite so gründlich wie sonst.\n");
});
