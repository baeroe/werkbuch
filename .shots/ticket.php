<?php
use App\Actions\Agents\OpenBaseCiTicket;
use App\Models\AgentProjectSettings;
use App\Models\Project;
use App\Models\User;
use App\Support\Actor;
use Tests\Support\FakeGitHub;

$github = FakeGitHub::connected();
$project = Project::query()->where('identifier', 'WEB')->sole();
FakeGitHub::link($project);
AgentProjectSettings::query()->updateOrCreate(['project_id' => $project->id], [...AgentProjectSettings::DEFAULTS, 'ticket_base_ci' => true]);
$sha = $github->commit('Merge feature', 'main');
$github->workflowRuns[$sha] = [['id' => 801, 'name' => 'tests', 'event' => 'push', 'head_branch' => 'main', 'status' => 'completed', 'conclusion' => 'failure', 'check_suite_id' => 701, 'html_url' => 'https://github.com/feldwerk/website/actions/runs/801']];
$github->checkRuns[$sha] = [
    ['id' => 901, 'name' => 'pest (3/8)', 'status' => 'completed', 'conclusion' => 'failure', 'html_url' => 'https://github.com/feldwerk/website/actions/runs/801/job/901', 'app' => ['slug' => 'github-actions'], 'check_suite' => ['id' => 701]],
    ['id' => 902, 'name' => 'e2e (phone-light)', 'status' => 'completed', 'conclusion' => 'timed_out', 'html_url' => 'https://github.com/feldwerk/website/actions/runs/801/job/902', 'app' => ['slug' => 'github-actions'], 'check_suite' => ['id' => 701]],
    ['id' => 903, 'name' => 'lint', 'status' => 'completed', 'conclusion' => 'success', 'html_url' => 'https://github.com/feldwerk/website/actions/runs/801/job/903', 'app' => ['slug' => 'github-actions'], 'check_suite' => ['id' => 701]],
];
$github->commitPulls[$sha] = [['number' => 48, 'merge_commit_sha' => $sha, 'html_url' => 'https://github.com/feldwerk/website/pull/48']];
echo OpenBaseCiTicket::run(Actor::system(User::defaultBot(), 'demo'), 700_000_001, $sha), ' ', App\Models\WorkItem::query()->latest('id')->first()->key, "\n";
