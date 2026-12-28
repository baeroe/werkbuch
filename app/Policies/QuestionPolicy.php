<?php

namespace App\Policies;

use App\Access\OrgRole;
use App\Access\Permission;
use App\Access\Visibility;
use App\Actions\Questions\AskQuestion;
use App\Models\Organization;
use App\Models\Question;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Who may do what with questions (WEBU-244, spec Zu tun 6.1). A question of an item the account does not see is a 404;
 * whoever sees the item reads its questions. Asking wants `item.edit` (members, admins, bots); answering is for the
 * addressee and org admins, picking an option with an action for who may change the item, withdrawing for the asker. A run token never answers (RunTokenGuard). A refusal to answer
 * carries its reason as the code of the response (Authorize, `answer_refusal` of QuestionResource).
 */
final class QuestionPolicy
{
    public function view(User $user, Question $question): Response
    {
        return self::sees($user, $question->workItem) ? Response::allow() : Response::denyAsNotFound();
    }

    public function create(User $user, WorkItem $item): Response
    {
        if (! self::sees($user, $item)) {
            return Response::denyAsNotFound();
        }

        return Visibility::can($user, Permission::ItemEdit, $item->project) ? Response::allow() : Response::deny(__('problem.detail.items_members_only'));
    }

    public function answer(User $user, Question $question): Response
    {
        if (! self::sees($user, $question->workItem)) {
            return Response::denyAsNotFound();
        }

        if ($question->addressee_id !== $user->id && Visibility::orgRole($user) !== OrgRole::Admin) {
            return Response::deny(__('problem.detail.question_addressee_only'), 'question_addressee_only');
        }
        // the answer to a secret becomes a variable of the project: as in the project settings (WEBU-245)
        $variable = ($question->input['kind'] ?? null) === AskQuestion::SECRET ? ($question->input['variable'] ?? '') : null;
        if ($variable !== null && Gate::forUser($user)->denies('manageAgentSettings', $question->workItem->project)) {
            return Response::deny(__('problem.detail.question_secret_forbidden', ['variable' => $variable]), 'question_secret_forbidden');
        }

        return Response::allow();
    }

    /**
     * An option with an action (WEBU-258) closes the item or starts its strand again: whoever may change the item picks it.
     * A question that releases (WEBU-264) tags the repo: only a person who may set up the project's repo (`manageAgentSettings`).
     * One that decides a skill proposal (WEBU-311) only a person who may approve it in the settings (`manageSkills`, org admins).
     */
    public function act(User $user, Question $question): Response
    {
        $skills = array_intersect([AskQuestion::APPROVE_SKILL, AskQuestion::REJECT_SKILL], array_column($question->options ?? [], 'action')) !== [];
        if ($skills && (! $user->isPerson() || Gate::forUser($user)->denies('manageSkills', Organization::class))) {
            return Response::deny(__('problem.detail.question_skill_forbidden'), 'question_skill_forbidden');
        }
        $releases = ($question->input['action'] ?? null) === AskQuestion::RELEASE || in_array(AskQuestion::RELEASE, array_column($question->options ?? [], 'action'), true);
        if ($releases && (! $user->isPerson() || Gate::forUser($user)->denies('manageAgentSettings', $question->workItem->project))) {
            return Response::deny(__('problem.detail.question_release_forbidden'), 'question_release_forbidden');
        }

        return Gate::forUser($user)->allows('update', $question->workItem) ? Response::allow() : Response::deny(__('problem.detail.question_action_forbidden'), 'question_action_forbidden');
    }

    public function withdraw(User $user, Question $question): Response
    {
        if (! self::sees($user, $question->workItem)) {
            return Response::denyAsNotFound();
        }

        return $question->asked_by === $user->id ? Response::allow() : Response::deny(__('problem.detail.question_asker_only'));
    }

    private static function sees(User $user, WorkItem $item): bool
    {
        return Visibility::roleIn($user, $item->project) !== null;
    }
}
