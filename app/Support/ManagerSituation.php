<?php

namespace App\Support;

use App\Actions\Agents\PauseThread;
use App\Actions\Links\MergeDependabotPullRequests;
use App\Actions\Questions\AskQuestion;
use App\Domain\Agents\RunPrompt;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Domain\GitHub\CiState;
use App\Domain\Releases\ReleaseMode;
use App\Domain\Releases\TagPatterns;
use App\Domain\Workflow\StateCategory;
use App\GitHub\GitHubApi;
use App\GitHub\GitHubUnavailable;
use App\GitHub\InstallationTokens;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\DependabotPullRequest;
use App\Models\Organization;
use App\Models\ProjectRepository;
use App\Models\Question;
use App\Models\RelationType;
use App\Models\SkillProposal;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemLinkCheck;
use App\Models\WorkItemRelation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;

/**
 * The situation of a round of the manager (spec Klaus 8.4) as data for its job: paused strands with their reason,
 * runs that failed since the last round, open strands with red, running or cancelled CI, silent strands, the backlog of the
 * projects whose backlog it keeps (without the items an open question or blocker holds), the Dependabot PRs werkbuch holds
 * (WEBU-303), its open questions and the
 * answers to them since the last round, the open release tickets (WEBU-266) and the open skill proposals with their texts (WEBU-311). Each part at most `LIMIT` lines, newest first; the release
 * part at most `LIMIT` release tickets, each with at most `LIMIT` tickets and `LIMIT` commits and a line „… n more“ for the rest. The rest it reads over MCP.
 * Titles go in as quoted data.
 */
final class ManagerSituation
{
    /** The lines of one part. */
    public const LIMIT = 30;

    /** The CI states of open strands the situation names, as it names them. */
    private const CI = [CiState::FAILURE => 'red', CiState::PENDING => 'running', CiState::CANCELLED => 'cancelled'];

    /** An open strand without a run for this long is silent. */
    public const SILENT_MINUTES = 60;

    /** The open proposals of one round that come with their texts (each up to `Skill::BODY_MAX`). */
    public const PROPOSALS_WITH_TEXT = 5;

    /** The parts of the situation: heading → lines. */
    public static function for(AgentRun $round, string $locale): string
    {
        $t = fn (string $en, string $de) => $locale === 'de' ? $de : $en;
        $since = self::lastRound($round);
        $bot = $round->bot_id;
        $parts = [
            $t('Paused strands (key · agent · reason · since)', 'Pausierte Stränge (Key · Agent · Grund · seit)') => self::paused(),
            $t('Failed runs since the last round (run · key · kind · status · error)', 'Gescheiterte Aufträge seit der letzten Runde (Auftrag · Key · Art · Status · Fehler)') => self::failed($since),
            $t('Open strands with red, running or cancelled CI (key · agent · pull request · CI)', 'Offene Stränge mit roter, laufender oder abgebrochener CI (Key · Agent · Pull Request · CI)') => self::checks(),
            $t('Silent strands, no run for '.self::SILENT_MINUTES.' minutes (key · agent · last run ended)', 'Stille Stränge, seit '.self::SILENT_MINUTES.' Minuten ohne Auftrag (Key · Agent · letzter Auftrag endete)') => self::silent(),
            $t('Backlog of the projects you keep (key · priority · title)', 'Backlog der Projekte, die du pflegst (Key · Priorität · Titel)') => self::backlog(),
            $t('Dependabot pull requests werkbuch holds (key · pull request · reason · since · red jobs · with)', 'Dependabot-Pull-Requests, die werkbuch hält (Key · Pull Request · Grund · seit · rote Jobs · bei)') => self::dependabot(),
            $t('Your open questions (key · to · question)', 'Deine offenen Rückfragen (Key · an · Frage)') => self::questions($bot),
            $t('Answers to your questions since the last round (key · question · option · note)', 'Antworten auf deine Rückfragen seit der letzten Runde (Key · Frage · Option · Notiz)') => self::answers($bot, $since),
            $t('Release tickets of the projects that release by tag (key · title · preparation · tag patterns · last release · base branch)', 'Release-Tickets der Projekte, die per Tag releasen (Key · Titel · Vorbereitung · Tag-Muster · letztes Release · Basis-Branch)') => self::releases($t),
            $t('Open skill proposals, oldest first (proposal · name · skill · project · ticket · proposed)', 'Offene Skill-Vorschläge, älteste zuerst (Vorschlag · Name · Skill · Projekt · Ticket · vorgeschlagen)') => self::proposals($t),
        ];

        $out = '';
        foreach ($parts as $heading => $lines) {
            $out .= "{$heading}:\n\n".RunPrompt::quote($lines === [] ? $t('none', 'keine') : implode("\n", $lines))."\n\n";
        }

        return $out;
    }

    /** When the round before this one was queued; a day ago for the first. */
    private static function lastRound(AgentRun $round): CarbonImmutable
    {
        $last = AgentRun::query()->where('type', RunType::Manage->value)->where('id', '<', $round->id)->orderByDesc('id')->value('created_at');

        return $last === null ? CarbonImmutable::now()->subDay() : CarbonImmutable::parse($last);
    }

    /** @return list<string> */
    private static function paused(): array
    {
        $threads = AgentThread::query()->where('status', AgentThread::PAUSED)->whereNotNull('work_item_id')
            ->orderByDesc('paused_at')->orderByDesc('id')->limit(self::LIMIT)->get();
        [$keys, $names] = self::keysAndNames($threads->pluck('work_item_id')->values()->all(), $threads->pluck('bot_id')->values()->all());

        return array_values($threads->map(fn (AgentThread $thread) => implode(' · ', [$keys[$thread->work_item_id] ?? '?', $names[$thread->bot_id] ?? '?',
            $thread->pause_reason.($thread->pause_reason === PauseThread::REASON && $thread->pause_kind !== null ? ' ('.implode(', ', array_filter([$thread->pause_kind, $thread->pause_cause])).')' : ''), $thread->paused_at?->toJSON() ?? '-']))->all());
    }

    /** @return list<string> */
    private static function failed(CarbonImmutable $since): array
    {
        return array_values(AgentRun::query()->with('workItem')->whereIn('status', [RunStatus::Failed->value, RunStatus::TimedOut->value, RunStatus::Lost->value])
            ->where('finished_at', '>=', $since)->where('type', '!=', RunType::Manage->value)
            ->orderByDesc('id')->limit(self::LIMIT)->get()
            ->map(fn (AgentRun $run) => implode(' · ', [$run->id, $run->workItem->key ?? '-', $run->type->value, $run->status->value, $run->error ?? '-']))
            ->all());
    }

    /** @return list<string> */
    private static function checks(): array
    {
        $found = [];
        $threads = AgentThread::query()->where('status', AgentThread::OPEN)->whereNotNull('work_item_id')->whereNotNull('pr_number')->orderBy('id')->get();
        foreach ($threads as $thread) {
            $link = AgentFlow::linkOf($thread);
            $said = $link === null ? null : self::CI[AgentFlow::ci($link)] ?? null;
            if ($said !== null && count($found) < self::LIMIT) {
                $found[] = [$thread, $said];
            }
        }
        [$keys, $names] = self::keysAndNames(array_map(fn (array $one) => $one[0]->work_item_id, $found), array_map(fn (array $one) => $one[0]->bot_id, $found));

        return array_map(fn (array $one) => implode(' · ', [$keys[$one[0]->work_item_id] ?? '?', $names[$one[0]->bot_id] ?? '?', "#{$one[0]->pr_number}", $one[1]]), $found);
    }

    /** @return list<string> */
    private static function silent(): array
    {
        $busy = AgentRun::query()->select('thread_id')->whereNotNull('thread_id')
            ->whereIn('status', [RunStatus::Queued->value, RunStatus::Waiting->value, RunStatus::Running->value, RunStatus::Canceling->value]);
        $quiet = CarbonImmutable::now()->subMinutes(self::SILENT_MINUTES);
        $found = [];
        $threads = AgentThread::query()->where('status', AgentThread::OPEN)->whereNotIn('id', $busy)->whereNotNull('work_item_id')->orderBy('id')->get();
        foreach ($threads as $thread) {
            $ended = AgentRun::query()->where('thread_id', $thread->id)->max('finished_at');
            if ($ended !== null && CarbonImmutable::parse($ended)->lessThan($quiet) && count($found) < self::LIMIT) {
                $found[] = [$thread, CarbonImmutable::parse($ended)->toJSON()];
            }
        }
        [$keys, $names] = self::keysAndNames(array_map(fn (array $one) => $one[0]->work_item_id, $found), array_map(fn (array $one) => $one[0]->bot_id, $found));

        return array_map(fn (array $one) => implode(' · ', [$keys[$one[0]->work_item_id] ?? '?', $names[$one[0]->bot_id] ?? '?', $one[1]]), $found);
    }

    /**
     * Open items on a state of the category `backlog` that are not deferred (spec Klaus 8.5), of the projects whose
     * backlog the manager keeps, by priority; one with an open question or an open blocker waits for it and is left out
     * until it is answered or closed (WEBU-260).
     *
     * @return list<string>
     */
    private static function backlog(): array
    {
        $today = CarbonImmutable::now(Organization::current()->timezone)->toDateString();

        return array_values(WorkItem::query()->with('project')
            ->whereIn('project_id', AgentProjectSettings::query()->select('project_id')->where('manager_backlog', true))
            ->whereHas('project', fn (Builder $project) => $project->whereNull('archived_at'))
            ->whereHas('state', fn (Builder $state) => $state->where('category', StateCategory::Backlog->value))
            ->whereNull('archived_at')->whereNull('closed_at')
            ->whereNotIn('id', Question::query()->select('work_item_id')->where('state', Question::OPEN))
            ->tap(fn (Builder $open) => $open->where(new Expression('0'), '=', WorkItem::blocks($open, false)))
            ->where(fn (Builder $due) => $due->whereNull('deferred_until')->orWhere('deferred_until', '<=', $today))
            ->orderByRaw("field(priority, 'urgent', 'high', 'medium', 'low', 'none')")->orderBy('id')->limit(self::LIMIT)->get()
            ->map(fn (WorkItem $item) => implode(' · ', [$item->key, $item->priority->value, self::line($item->title)]))
            ->all());
    }

    /**
     * The open Dependabot PRs werkbuch holds at their head (MergeDependabotPullRequests::handOver), of every project, by
     * project and number, with the reason, since when, the red checks of the head and who has the item: the manager, or
     * the lead of a project the manager cannot take; one with an open question or an open blocker waits for it and is left
     * out, as in the backlog, and so is one whose question was answered „Später“ (`later`) since it was held (WEBU-304).
     *
     * @return list<string>
     */
    private static function dependabot(): array
    {
        $rows = DependabotPullRequest::query()->with('item.project')->where('status', DependabotPullRequest::OPEN)->whereNotNull('held_reason')
            ->whereHas('item', fn (Builder $item) => $item->whereNull('archived_at')->whereNull('closed_at')
                ->whereNotIn('id', Question::query()->select('work_item_id')->where('state', Question::OPEN))
                ->tap(fn (Builder $open) => $open->where(new Expression('0'), '=', WorkItem::blocks($open, false))))
            ->whereNotExists(Question::query()->whereColumn('questions.work_item_id', 'dependabot_pull_requests.work_item_id')
                ->where('state', Question::ANSWERED)->where('option_id', AskQuestion::LATER)->whereColumn('answered_at', '>=', 'dependabot_pull_requests.held_at'))
            ->orderBy('project_id')->orderBy('number')->get();

        // lazy: no PR is looked up past the limit
        $found = array_values($rows->lazy()->map(fn (DependabotPullRequest $row) => [$row, MergeDependabotPullRequests::linkOf($row)->first()])
            ->filter(fn (array $one) => $one[1] !== null && $one[0]->heldAt($one[1]->head_sha))->take(self::LIMIT)->all());
        [, $names] = self::keysAndNames([], array_map(fn (array $one) => $one[0]->item->assignee_id ?? null, $found));

        return array_map(function (array $one) use ($names): string {
            [$row, $pr] = $one;
            $red = array_map(fn (WorkItemLinkCheck $check) => $check->name, array_filter($pr->headChecks(), fn (WorkItemLinkCheck $check) => CiState::red($check->status, $check->conclusion)));

            return implode(' · ', [$row->item->key ?? '?', "{$pr->repository}#{$pr->number}", $row->held_reason, $row->held_at?->toJSON() ?? '-',
                $red === [] ? '-' : implode(', ', $red), $names[$row->item->assignee_id ?? ''] ?? '-']);
        }, $found);
    }

    /** @return list<string> */
    private static function questions(string $bot): array
    {
        $questions = Question::query()->where('asked_by', $bot)->where('state', Question::OPEN)->orderBy('id')->limit(self::LIMIT)->get();
        [$keys, $names] = self::keysAndNames($questions->pluck('work_item_id')->values()->all(), $questions->pluck('addressee_id')->values()->all());

        return array_values($questions->map(fn (Question $question) => implode(' · ', [$keys[$question->work_item_id] ?? '?', $names[$question->addressee_id] ?? '?', self::line($question->summary)]))
            ->all());
    }

    /** @return list<string> */
    private static function answers(string $bot, CarbonImmutable $since): array
    {
        $questions = Question::query()->where('asked_by', $bot)->where('state', Question::ANSWERED)->where('answered_at', '>=', $since)
            ->orderBy('id')->limit(self::LIMIT)->get();
        [$keys] = self::keysAndNames($questions->pluck('work_item_id')->values()->all(), []);

        return array_values($questions->map(fn (Question $question) => implode(' · ', [
            $keys[$question->work_item_id] ?? '?', self::line($question->summary),
            self::chosen($question),
            self::line($question->note ?? '-'),
        ]))
            ->all());
    }

    /**
     * The open release tickets of the projects in the release mode `tags` (spec Klaus 8.4, Zu tun 9): the setting, the
     * last release, the tickets related to it, the commits on the base branch since the last release (asked from GitHub
     * now, as the checkouts are), the items that block it (the release PR of `pull_request`) with state, CI and review,
     * every open question at it (also one of werkbuch) with the tickets related since, and until when „Später“ holds.
     *
     * @param  callable(string, string): string  $t
     * @return list<string>
     */
    private static function releases(callable $t): array
    {
        $tickets = WorkItem::query()->with('project')->whereIn('id', ProjectRepository::query()->select('release_open_item_id')->where('release_mode', ReleaseMode::Tags->value))
            ->whereNull('closed_at')->whereNull('archived_at')
            ->whereHas('project', fn (Builder $project) => $project->whereNull('archived_at')->whereNull('deleting_at'))->orderBy('id')->limit(self::LIMIT)->get();

        $lines = [];
        foreach ($tickets as $ticket) {
            array_push($lines, ...self::release($ticket, ProjectRepository::query()->with('repository.installation.app')->where('project_id', $ticket->project_id)->firstOrFail(), $t));
        }

        return $lines;
    }

    /**
     * @param  callable(string, string): string  $t
     * @return list<string>
     */
    private static function release(WorkItem $ticket, ProjectRepository $link, callable $t): array
    {
        $last = $link->released_name ?? ($link->released_sha === null ? '-' : substr($link->released_sha, 0, 7));
        $lines = [implode(' · ', [$ticket->key, self::line($ticket->title), $link->release_prepare, implode(', ', $link->release_tag_patterns ?? TagPatterns::DEFAULT), $last, $link->base_branch])];

        $relates = RelationType::query()->where('built_in', 'relates')->value('id');
        $joined = WorkItemRelation::query()->where('type_id', $relates)->where(fn ($query) => $query->where('source_id', $ticket->id)->orWhere('target_id', $ticket->id))->get()
            ->mapWithKeys(fn (WorkItemRelation $relation) => [($relation->source_id === $ticket->id ? $relation->target_id : $relation->source_id) => $relation->created_at]);
        $related = WorkItem::query()->whereIn('id', $joined->keys());
        $items = (clone $related)->with(['project', 'state'])->orderBy('number')->limit(self::LIMIT)->get();
        $lines[] = '  '.$t('Tickets (key · state · title):', 'Tickets (Key · Status · Titel):');
        array_push($lines, ...($items->isEmpty() ? ['  - '.$t('none', 'keine')] : [...$items->map(fn (WorkItem $item) => "  - {$item->key} · {$item->state->name} · ".self::line($item->title))->values()->all(), ...self::more($related->count(), $t)]));

        $lines[] = '  '.$t("Commits on {$link->base_branch} since {$last}, newest first:", "Commits auf {$link->base_branch} seit {$last}, neueste zuerst:");
        array_push($lines, ...self::commits($link, $t));

        $lines[] = '  '.$t('Blocked by (key · state · pull request · CI · review):', 'Blockiert von (Key · Status · Pull Request · CI · Review):');
        $blockers = AgentFlow::blockersOf($ticket->id)->with(['project', 'state'])->orderBy('number')->get();
        array_push($lines, ...($blockers->isEmpty() ? ['  - '.$t('none', 'keins')] : $blockers->map(fn (WorkItem $item) => '  - '.self::prepared($item))->values()->all()));

        $questions = Question::query()->where('work_item_id', $ticket->id)->where('state', Question::OPEN)->orderBy('id')->get();
        $names = User::query()->whereIn('id', [...$questions->pluck('asked_by')->filter(), ...$questions->pluck('addressee_id')])->pluck('name', 'id');
        foreach ($questions as $question) {
            // a relation keeps whole seconds, the question microseconds: a ticket of the same second counts as since (WEBU-288)
            $asked = $question->created_at?->copy()->startOfSecond();
            $since = $joined->filter(fn ($at) => $at >= $asked)->keys()->all();
            $new = WorkItem::query()->with('project')->whereIn('id', $since)->orderBy('number')->get()->map(fn (WorkItem $item) => $item->key)->implode(', ');
            $lines[] = '  '.$t('Open question', 'Offene Rückfrage').' · '.($question->asked_by === null ? 'werkbuch' : $names[$question->asked_by] ?? '?').' → '.($names[$question->addressee_id] ?? '?').' · '
                .self::line($question->summary).' · '.$t('tickets since: ', 'Tickets seither: ').($new === '' ? '-' : $new);
        }

        $until = AskQuestion::laterUntil($ticket);
        if ($until !== null) {
            $lines[] = '  '.$t("Put off („later“): no release question before {$until->toJSON()}, unless a ticket joins.", "Später gewählt: keine Release-Rückfrage vor {$until->toJSON()}, außer ein Ticket kommt dazu.");
        }

        return $lines;
    }

    /**
     * The open skill proposals (WEBU-311), oldest first, each with the keys of the questions about it (open or answered): one
     * with an open question without its texts, the first `PROPOSALS_WITH_TEXT` others (an answer that decided nothing too)
     * with description, reason and text, and for a new version the text of the skill now.
     * Only the round gets these texts; every other run token lists proposals without them (WEBU-310).
     *
     * @param  callable(string, string): string  $t
     * @return list<string>
     */
    private static function proposals(callable $t): array
    {
        $proposals = SkillProposal::query()->with(['skill', 'project', 'workItem.project', 'workItem.state'])->where('status', SkillProposal::OPEN)->orderBy('created_at')->orderBy('id')->limit(self::LIMIT)->get();
        $total = SkillProposal::query()->where('status', SkillProposal::OPEN)->count();
        $lines = [];
        $texts = 0;
        foreach ($proposals as $proposal) {
            $item = $proposal->workItem;
            $lines[] = implode(' · ', [$proposal->id, $proposal->name, $proposal->skill === null ? $t('new', 'neu') : $t("new version of {$proposal->skill->name} (version {$proposal->skill->version})", "neue Fassung von {$proposal->skill->name} (Version {$proposal->skill->version})"),
                $proposal->project->identifier ?? '-', $item === null ? '-' : "{$item->key} ({$item->state->name})", $proposal->created_at?->toJSON() ?? '-']);
            $asked = Question::query()->with('workItem.project')->whereIn('state', [Question::OPEN, Question::ANSWERED])->whereJsonContains('options', [['proposal_id' => $proposal->id]])->orderBy('id')->get();
            if ($asked->isNotEmpty()) {
                $lines[] = '  '.$t('Asked: ', 'Gefragt: ').$asked->map(fn (Question $question) => "{$question->workItem->key} (".($question->state === Question::OPEN ? $t('open', 'offen') : $t('answered', 'beantwortet')).')')->implode(', ');
            }
            $waits = $asked->contains('state', Question::OPEN);
            if (! $waits && $texts++ < self::PROPOSALS_WITH_TEXT) {
                $lines[] = '  '.$t('Description: ', 'Beschreibung: ').self::line($proposal->description);
                $lines[] = '  '.$t('Reason: ', 'Anlass: ').self::line($proposal->reason);
                $lines[] = '  '.$t('Text:', 'Text:');
                array_push($lines, ...self::indented($proposal->body));
                if ($proposal->skill !== null) {
                    $lines[] = '  '.$t('Text of the skill now:', 'Text des Skills heute:');
                    array_push($lines, ...self::indented($proposal->skill->body));
                }
            } elseif (! $waits) {
                $lines[] = '  '.$t('Text in a later round.', 'Text in einer späteren Runde.');
            }
        }

        return [...$lines, ...self::more($total, $t)];
    }

    /**
     * A text line by line, indented under its proposal.
     *
     * @return list<string>
     */
    private static function indented(string $text): array
    {
        return array_map(fn (string $line) => rtrim('    '.$line), explode("\n", str_replace("\r", '', $text)));
    }

    /**
     * The commits on the base branch since the last release, newest first, the first line of each.
     *
     * @param  callable(string, string): string  $t
     * @return list<string>
     */
    private static function commits(ProjectRepository $link, callable $t): array
    {
        try {
            $commits = $link->released_sha === null ? [] : GitHubApi::compare(InstallationTokens::forLink($link, ManagerRounds::READ)['token'], $link->repository->full_name, $link->released_sha, $link->base_branch);
        } catch (GitHubUnavailable $e) {
            return ['  - '.$t('GitHub did not answer: ', 'GitHub antwortete nicht: ').$e->getMessage()];
        }
        $lines = array_map(fn (array $commit) => '  - '.substr($commit['sha'], 0, 7).' '.self::line(explode("\n", $commit['message'], 2)[0]), array_slice(array_reverse($commits), 0, self::LIMIT));

        return $lines === [] ? ['  - '.$t('none', 'keine')] : [...$lines, ...self::more(count($commits), $t)];
    }

    /**
     * The line „… n more“ of a list of `$total` shortened to `LIMIT`, none when nothing is left out.
     *
     * @param  callable(string, string): string  $t
     * @return list<string>
     */
    private static function more(int $total, callable $t): array
    {
        $more = $total - self::LIMIT;

        return $more > 0 ? ['  - '.$t("… {$more} more", "… {$more} weitere")] : [];
    }

    /** A blocker of a release ticket: its state and the PR of its last strand with CI and review as the link shows them. */
    private static function prepared(WorkItem $item): string
    {
        $thread = AgentThread::query()->where('work_item_id', $item->id)->whereNotNull('pr_number')->orderByDesc('id')->first();
        $link = $thread === null ? null : AgentFlow::linkOf($thread);

        return implode(' · ', [$item->key, $item->state->name, $thread === null ? '-' : "#{$thread->pr_number}", $link?->ci() ?? '-', $link->review ?? '-']);
    }

    /** The label of the chosen option, with the action werkbuch did for it (WEBU-258). */
    private static function chosen(Question $question): string
    {
        $option = $question->chosenOption();

        return $option === null ? '-' : $option['label'].(isset($option['action']) ? " (`{$option['action']}`)" : '');
    }

    /**
     * The keys of items and the names of accounts by ID.
     *
     * @param  array<mixed>  $items
     * @param  array<mixed>  $users
     * @return array{array<string, string>, array<string, string>}
     */
    private static function keysAndNames(array $items, array $users): array
    {
        $keys = WorkItem::query()->with('project')->whereIn('id', array_unique($items))->get()->mapWithKeys(fn (WorkItem $item) => [$item->id => $item->key])->all();

        return [$keys, User::query()->whereIn('id', array_unique($users))->pluck('name', 'id')->all()];
    }

    private static function line(string $text): string
    {
        return str_replace(["\n", "\r"], ' ', $text);
    }
}
