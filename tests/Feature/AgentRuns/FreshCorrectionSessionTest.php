<?php

use App\Actions\AgentRuns\EnqueueRun;
use App\Models\AgentProjectSettings;
use App\Models\AgentThread;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use Tests\Support\AgentWorld;

/*
 * Corrections with a new session (WEBU-109): off, a correction resumes the session of its strand as before; on, it
 * starts without one and reads the diff of its branch first, conflicts and comments still resume, and the new session
 * the correction reports is the strand's from then on.
 */

$claim = fn (string $token) => test()->postJson('/api/runner/claim', [], AgentWorld::headers($token))->assertOk()->json('run');
$hint = 'You start in a new session without the earlier runs of this strand';

beforeEach(function () {
    $this->project = Project::factory()->identifier('WEB')->create();
    $this->agent = AgentWorld::agent([$this->project]);
    [$this->runner, $this->token] = AgentWorld::runner();
    $this->item = WorkItem::factory()->create(['project_id' => $this->project->id]);
    $this->thread = AgentThread::factory()->create([
        'bot_id' => $this->agent->id, 'work_item_id' => $this->item->id, 'project_id' => $this->project->id, 'runner_id' => $this->runner->id,
        'session_id' => 'sess-1', 'branch' => 'agent/x', 'base_branch' => 'main', 'repository_github_id' => 42,
    ]);
    // work for a review of its PR, a conflict or a comment (WEBU-116: told apart by the cause)
    $this->enqueue = fn (string $step) => EnqueueRun::run(Actor::system(User::defaultBot(), 'test'), $this->agent, $this->project, $this->item, 'work', $this->thread,
        $step === 'correction' ? ['findings' => 'No test.'] : ['question' => 'Why?'],
        [match ($step) {
            'correction' => ['kind' => 'pull_request', 'reason' => 'review'],
            'conflict' => ['kind' => 'pull_request', 'reason' => 'conflict'],
            default => ['kind' => 'comment', 'comment_ids' => []],
        }], $step === 'comment');
});

it('resumes the session of the strand in a correction while the setting is off', function () use ($claim, $hint) {
    ($this->enqueue)('correction');

    $run = $claim($this->token);
    expect($run['thread']['session_id'])->toBe('sess-1')
        ->and($run['prompt'])->not->toContain($hint)
        ->and(AgentProjectSettings::of($this->project->id)->fresh_correction_session)->toBeFalse();
});

it('starts a correction without the session and with the diff to read, conflicts and comments resume, and keeps the new session at the strand', function () use ($claim, $hint) {
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'fresh_correction_session' => true]);

    $correction = ($this->enqueue)('correction');
    $run = $claim($this->token);
    expect($run['id'])->toBe($correction->id)
        ->and($run['thread']['session_id'])->toBeNull()
        ->and($run['prompt'])->toContain($hint.': before anything else, read the diff of the branch `agent/x` against its base `main` (`git diff origin/main...HEAD`)');

    $this->postJson("/api/runner/runs/{$correction->id}/result", ['attempt' => 1, 'status' => 'succeeded', 'session_id' => 'sess-2'], AgentWorld::headers($this->token))->assertOk();
    expect($this->thread->fresh()->session_id)->toBe('sess-2');

    foreach (['conflict', 'comment'] as $type) {
        $next = ($this->enqueue)($type);
        $run = $claim($this->token);
        expect([$run['id'], $run['thread']['session_id']])->toBe([$next->id, 'sess-2'])
            ->and($run['prompt'])->not->toContain($hint);
        $this->postJson("/api/runner/runs/{$next->id}/result", ['attempt' => 1, 'status' => 'succeeded', 'text' => 'Done.'], AgentWorld::headers($this->token))->assertOk();
    }
});

it('words the hint in German for a German organization and leaves it out without a repository', function () use ($claim, $hint) {
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'fresh_correction_session' => true]);
    Organization::current()->update(['locale' => 'de']);
    $first = ($this->enqueue)('correction');
    expect($claim($this->token)['prompt'])->toContain('Du startest in einer neuen Sitzung ohne die bisherigen Aufträge dieses Strangs: lies vor allem anderen den Diff');
    $this->postJson("/api/runner/runs/{$first->id}/result", ['attempt' => 1, 'status' => 'succeeded'], AgentWorld::headers($this->token))->assertOk();

    Organization::current()->update(['locale' => 'en']);
    $this->thread->forceFill(['repository_github_id' => null])->save();
    ($this->enqueue)('correction');
    $run = $claim($this->token);
    expect($run['thread']['session_id'])->toBeNull()->and($run['prompt'])->not->toContain($hint);
});
