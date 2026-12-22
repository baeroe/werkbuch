<?php

use App\Actions\Questions\AskQuestion;
use App\Domain\Agents\Hold;
use App\Domain\Agents\Pause;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Domain\Releases\ReleaseMode;
use App\Domain\Releases\ReleasePrepare;
use App\Domain\Workflow\AgentStep;
use App\Models\AgentRun;
use App\Models\DependabotPullRequest;
use App\Support\AgentFlow;

// The handbook of the manager (spec Klaus 8.4) goes into every round: a change of the flow of the agents changes it in the same PR.
it('names every cause, pause, step, kind of run and release step of the flow in the handbook of the manager', function (string $locale) {
    $handbook = (string) file_get_contents(repo_path("resources/agents/manager/{$locale}.md"));
    $names = [
        ...AgentRun::CAUSES, ...AgentFlow::PAUSE_REASONS, ...array_column(Pause::cases(), 'value'), ...array_column(Hold::cases(), 'value'), ...array_column(AgentStep::cases(), 'value'),
        ...AgentRun::WAITING_REASONS, ...RunStatus::VALUES, ...RunType::ALL, ...AskQuestion::ACTIONS,
        // releases (WEBU-266): the modes it releases in or leaves, the preparations, „Später“ and its refusal
        ReleaseMode::Tags->value, ReleaseMode::Branches->value, ...array_column(ReleasePrepare::cases(), 'value'), AskQuestion::LATER, 'question_release_later',
        // the reasons of a Dependabot PR werkbuch hands to it (WEBU-303)
        ...DependabotPullRequest::MANAGER_REASONS,
    ];

    $missing = array_values(array_filter(array_unique($names), fn (string $name) => ! str_contains($handbook, "`{$name}`")));

    expect($missing)->toBe([], "resources/agents/manager/{$locale}.md does not name: ".implode(', ', $missing));
})->with(['en', 'de']);
