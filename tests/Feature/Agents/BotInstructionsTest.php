<?php

use App\Actions\Agents\SaveAgentRule;
use App\Domain\Agents\RunType;
use App\Events\EventType;
use App\Models\Project;
use App\Models\User;
use App\Support\RunPrompts;
use Tests\Support\AgentWorld;

/*
 * The description of a bot (spec Agenten 9.3, WEBU-114): Markdown at the agent configuration, set by org admins only,
 * the second layer of every prompt of the bot (work and review), right after the contract; empty is no layer.
 */

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->project = Project::factory()->identifier('WEB')->create();
    $this->agent = AgentWorld::agent([$this->project]);
    $this->path = "/api/v1/bots/{$this->agent->id}/agent";
    $this->body = ['enabled' => true, 'runner_ids' => [], 'cli' => 'claude', 'model' => 'sonnet', 'models' => []];
});

it('saves the description, keeps it when left out, clears it when empty and records old and new text', function () {
    $this->actingAs($this->admin)->getJson($this->path)->assertOk()->assertJsonPath('data.instructions', null);

    $this->putJson($this->path, [...$this->body, 'instructions' => "  Du bist Kira.\n\nSkills: pest  "])->assertOk()
        ->assertJsonPath('data.instructions', "Du bist Kira.\n\nSkills: pest");
    expect(eventsOf(EventType::AgentConfigUpdated)->last()->changes)->toMatchArray(['instructions' => ['old' => null, 'new' => "Du bist Kira.\n\nSkills: pest"]]);

    $this->putJson($this->path, [...$this->body, 'instructions' => 'Du bist Kira.'])->assertOk();
    expect(eventsOf(EventType::AgentConfigUpdated)->last()->changes)->toBe(['instructions' => ['old' => "Du bist Kira.\n\nSkills: pest", 'new' => 'Du bist Kira.']]);

    $count = eventsOf(EventType::AgentConfigUpdated)->count();
    $this->putJson($this->path, $this->body)->assertOk()->assertJsonPath('data.instructions', 'Du bist Kira.');
    expect(eventsOf(EventType::AgentConfigUpdated))->toHaveCount($count);

    $this->putJson($this->path, [...$this->body, 'instructions' => str_repeat('x', SaveAgentRule::BODY_MAX + 1)])->assertUnprocessable()
        ->assertJsonValidationErrors(['instructions' => 'The text is at most 20000 characters long.']);
    $this->putJson($this->path, [...$this->body, 'instructions' => '  '])->assertOk()->assertJsonPath('data.instructions', null);
    $this->putJson($this->path, [...$this->body, 'instructions' => 'Wieder da.'])->assertOk();
    $this->putJson($this->path, [...$this->body, 'instructions' => null])->assertOk()->assertJsonPath('data.instructions', null);
});

it('lets only org admins change the description', function () {
    $this->actingAs(User::factory()->create())->putJson($this->path, [...$this->body, 'instructions' => 'Mehr Rechte.'])->assertForbidden();

    $this->actingAs($this->admin)->getJson($this->path)->assertJsonPath('data.instructions', null);
});

it('puts the description right after the contract into every prompt of the bot, and no layer when empty', function (RunType $type) {
    $prompt = fn () => RunPrompts::for(AgentWorld::run($this->agent, $this->project, $type))['system_prompt'];

    expect($prompt())->not->toContain('# Who you are');

    $this->actingAs($this->admin)->putJson($this->path, [...$this->body, 'instructions' => 'Du bist Kira, Mitarbeiterin im Team.'])->assertOk();
    $system = $prompt();

    expect($system)->toContain("\n\n# Who you are\n\nDu bist Kira, Mitarbeiterin im Team.\n\n# Working rules of the organization")
        ->and(strpos($system, '# Who you are'))->toBeGreaterThan(strpos($system, '# Contract'));

    // another bot does not get it
    $other = AgentWorld::agent([$this->project], [], 'Rolf');
    expect(RunPrompts::for(AgentWorld::run($other, $this->project, $type))['system_prompt'])->not->toContain('Kira');
})->with([RunType::Task, RunType::Review]);
