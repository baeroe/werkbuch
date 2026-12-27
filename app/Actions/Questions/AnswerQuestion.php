<?php

namespace App\Actions\Questions;

use App\Access\Authorize;
use App\Actions\AgentRuns\RetryRun;
use App\Actions\Agents\AwaitAnswer;
use App\Actions\Agents\PauseThread;
use App\Actions\Agents\ResumeThread;
use App\Actions\Agents\SetProjectVariables;
use App\Actions\GitHub\DisconnectGitHub;
use App\Actions\Releases\PublishRelease;
use App\Actions\Skills\ApproveSkillProposal;
use App\Actions\Skills\RejectSkillProposal;
use App\Actions\WorkItems\TransitionWorkItem;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Jobs\PublishReleaseJob;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\Question;
use App\Models\SkillProposal;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\CatalogLock;
use App\Support\ItemLock;
use App\Support\ProjectLock;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Answers an open question (`POST /api/v1/questions/{question}/answer`, WEBU-244, spec Zu tun 6.1): its addressee or an
 * org admin, never through the token of a run (RunTokenGuard). The answer is one of the options (`option_id`) and/or
 * the input (`value`), as the question offers them, at least one, and an optional `note`. A question that is no longer
 * open is 409 `question_not_open`, one in an archived project 409 `project_archived`. `question.answered` hangs on the item with `meta.question_id` and `meta.option_id`,
 * never the value. The value of a secret is never stored here (WEBU-245, spec Zu tun 6.3): it becomes the project
 * variable `input.variable` through SetProjectVariables, which wants the right to set variables (QuestionPolicy). The
 * strand of the agent that asked stops waiting (AwaitAnswer); the answer wakes it after the commit (FollowEvent, cause `answer`).
 * An option with an action (WEBU-258, spec Zu tun 6.1) is done in the same transaction with the actor who answers, never
 * the asker: `close` moves the item to the state of the step `merged` (else the first Completed one), `retry` starts its
 * held strand again: one that waits for GitHub as „Weitermachen“ (ResumeThread, and past the brake it reaches there as below), one whose last run failed or was
 * canceled as „Erneut starten“ (RetryRun), one past a brake by giving the item back to the bot (the brakes start from zero). Who may not change the item gets 403 `question_action_forbidden`; an action that fails rolls the answer
 * back with its problem (409 `question_retry_nothing` without a strand to go on), the question stays open. `release`
 * (WEBU-264) tags the tag of the option, or the value of an input with that action, after the commit (PublishReleaseJob):
 * one that is no release of the project (also a typed one where a release PR carries the version, WEBU-289) is 422 at
 * `option_id` or `value`; a failure of GitHub comes later as a question. `approve_skill` and `reject_skill` (WEBU-311) decide
 * a proposal through ApproveSkillProposal and RejectSkillProposal, only for an org admin (`question_skill_forbidden`);
 * a rejection without note and without the option's `reason` is 422 at `note`, a proposal decided meanwhile 409.
 */
final class AnswerQuestion
{
    use AsAction;

    /** The keys of the body (the OpenAPI document names them, K15); others are passed over. */
    public const FIELDS = ['option_id', 'value', 'note'];

    /** The longest value by the kind of the input. */
    public const VALUE_MAX = ['text' => 500, 'textarea' => 10000, AskQuestion::SECRET => SetProjectVariables::VALUE_MAX];

    public const NOTE_MAX = 1000;

    /**
     * @param  array<array-key, mixed>  $input
     *
     * @throws ValidationException
     * @throws Problem
     */
    public function handle(Actor $actor, Question $question, array $input): Question
    {
        Authorize::check($actor, 'answer', $question);

        $options = array_column($question->options ?? [], 'id');
        $kind = $question->input['kind'] ?? null;
        /** @var array{option_id?: string|null, value?: string|null, note?: string|null} $valid */
        $valid = Validator::make($input, [
            'option_id' => $options === [] ? ['prohibited'] : ['nullable', 'string', Rule::in($options)],
            'value' => $kind === null ? ['prohibited'] : ['nullable', 'string', 'max:'.self::VALUE_MAX[$kind], ...($kind === AskQuestion::SECRET ? ['not_regex:/\x00/'] : [])],
            'note' => ['nullable', 'string', 'max:'.self::NOTE_MAX],
        ], [
            'option_id.prohibited' => __('field.question.no_options'),
            'option_id.in' => __('field.question.option_unknown', ['allowed' => implode(', ', $options)]),
            'value.prohibited' => __('field.question.no_input'),
            'value.not_regex' => __('field.variable.value_invalid', ['max' => SetProjectVariables::VALUE_MAX]),
        ])->validate();

        $optionId = $valid['option_id'] ?? null;
        $value = isset($valid['value']) && trim($valid['value']) !== '' ? $valid['value'] : null;
        if ($optionId === null && $value === null) {
            throw ValidationException::withMessages([$options === [] ? 'value' : 'option_id' => __('field.question.answer_required')]);
        }
        $note = isset($valid['note']) && trim($valid['note']) !== '' ? trim($valid['note']) : null;

        $variable = $kind === AskQuestion::SECRET ? ($question->input['variable'] ?? null) : null;
        $option = $optionId === null ? null : array_find($question->options ?? [], fn (array $option) => $option['id'] === $optionId);
        // the chosen option acts; without one a typed release tag does (WEBU-264, „Andere Version“)
        $action = $option === null ? ($value === null ? null : ($question->input['action'] ?? null)) : ($option['action'] ?? null);
        if ($action !== null) {
            Authorize::check($actor, 'act', $question);
        }
        $tag = $action !== AskQuestion::RELEASE ? null : ($option === null ? trim((string) $value) : ($option['tag'] ?? ''));
        $error = $tag === null ? null : PublishRelease::tagError($question->workItem->project, $tag, $option === null);
        if ($error !== null) {
            throw ValidationException::withMessages([$option === null ? 'value' : 'option_id' => $error]);
        }

        $skill = in_array($action, [AskQuestion::APPROVE_SKILL, AskQuestion::REJECT_SKILL], true) ? $option : null;
        if ($action === AskQuestion::REJECT_SKILL && ($note ?? $option['reason'] ?? null) === null) {
            throw ValidationException::withMessages(['note' => __('field.question.reason_required')]);
        }

        return DB::transaction(function () use ($actor, $question, $optionId, $value, $note, $variable, $action, $tag, $skill): Question {
            if ($skill !== null) {
                // as in the settings: the catalog, then the projects it is switched on in, before the item (the order of the locks)
                CatalogLock::take();
                $projects = Project::query()->whereIn('id', $skill['project_ids'] ?? [])->orderBy('id')->get();
                $projects->each(fn (Project $project) => ProjectLock::lock($project));
            }
            if ($variable !== null) {
                // the variable as in the project settings: the project before the item (the order of the locks)
                CatalogLock::share();
                ProjectLock::lock($question->workItem->project);
            }
            $locked = ItemLock::take($question->workItem, $variable === null);
            ItemLock::refuseArchived($locked);
            $fresh = self::open($question);
            if ($variable !== null && $value !== null) {
                SetProjectVariables::put($actor, $locked->project, $variable, $value);
            }

            $fresh->forceFill([
                'state' => Question::ANSWERED, 'option_id' => $optionId, 'value' => $variable === null ? $value : null, 'note' => $note,
                'answered_by' => $actor->user->id, 'answered_at' => $fresh->freshTimestamp(),
            ])->save();
            AwaitAnswer::release($fresh);
            EventRecorder::record(EventType::QuestionAnswered, $actor, $locked, $locked->project, null, ['question_id' => $fresh->id, 'option_id' => $optionId]);
            // after the answer: closing withdraws the open questions of the item, this one is no longer open
            if ($tag !== null) {
                // GitHub never under a lock: the job tags after the commit, a failure becomes a question of werkbuch
                PublishReleaseJob::dispatch($fresh->id, $tag)->afterCommit();
            } elseif ($skill !== null) {
                self::decide($actor, $skill, $note);
            } elseif ($action !== null) {
                self::act($actor, $locked, $action);
            }

            return GetQuestion::loaded($fresh, $actor->user);
        }, 3);
    }

    /**
     * Approves or rejects the proposal of the chosen option (WEBU-311) as an org admin would in the settings: approved in
     * the manager's version if the option has one, switched on in its projects; rejected with the note, else its reason.
     *
     * @param  array{id: string, label: string, action?: string, tag?: string, proposal_id?: string, project_ids?: list<string>, description?: string, body?: string, reason?: string}  $option
     *
     * @throws Problem
     * @throws ValidationException
     */
    private static function decide(Actor $actor, array $option, ?string $note): void
    {
        $proposal = SkillProposal::query()->find($option['proposal_id'] ?? '') ?? throw Problem::notFound();
        if (($option['action'] ?? null) === AskQuestion::REJECT_SKILL) {
            RejectSkillProposal::run($actor, $proposal, ['reason' => $note ?? $option['reason'] ?? '']);

            return;
        }
        ApproveSkillProposal::run($actor, $proposal, Arr::only($option, ['description', 'body']), $option['project_ids'] ?? null);
    }

    /**
     * Does the action of the chosen option at the locked item, with the rights of the actor.
     *
     * @throws Problem
     * @throws ValidationException
     */
    private static function act(Actor $actor, WorkItem $item, string $action): void
    {
        if ($action === 'close') {
            TransitionWorkItem::run($actor, $item, ['to_state_id' => Workflow::query()->findOrFail($item->project->workflow_id)->doneState()]);

            return;
        }

        $thread = AgentFlow::threadAt($item->id);
        $last = $thread === null ? null : AgentRun::query()->where('thread_id', $thread->id)->orderByDesc('id')->first();
        if ($thread !== null && $thread->status === AgentThread::PAUSED && $thread->pause_reason === DisconnectGitHub::REASON) {
            if (! ResumeThread::run($actor, $item)['braked']) {
                return;
            }
            // its brakes kept counting and held it for the person again: the pick goes on past the brake below
            $thread->refresh();
            $item = WorkItem::query()->findOrFail($item->id);
        } elseif ($last !== null && $last->status->retryable()) {
            RetryRun::run($actor, $last);

            return;
        }

        if ($thread !== null && $thread->status === AgentThread::PAUSED && $thread->pause_reason === PauseThread::REASON && $item->assignee_id !== $thread->bot_id) {
            // past a brake „Erneut starten“ is the assignment back to the bot (WakeAgent: a person sets the brakes to zero)
            UpdateWorkItem::run($actor, $item, ['assignee_id' => $thread->bot_id]);
        } else {
            throw Problem::conflict('question_retry_nothing', [], __('problem.detail.question_retry_nothing', ['key' => $item->key]));
        }
    }

    /**
     * The question as it is now under the lock of its item, while it is open.
     *
     * @throws Problem 409 `question_not_open`
     */
    public static function open(Question $question): Question
    {
        $fresh = Question::query()->lockForUpdate()->findOrFail($question->id);
        if ($fresh->state !== Question::OPEN) {
            throw Problem::conflict('question_not_open', [], __('problem.detail.question_not_open'));
        }

        return $fresh;
    }
}
