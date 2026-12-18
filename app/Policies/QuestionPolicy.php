<?php

namespace App\Policies;

use App\Access\OrgRole;
use App\Access\Permission;
use App\Access\Visibility;
use App\Models\Question;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Auth\Access\Response;

/**
 * Who may do what with questions (WEBU-244, spec Zu tun 6.1). A question of an item the account does not see is a 404;
 * whoever sees the item reads its questions. Asking wants `item.edit` (members, admins, bots); answering is for the
 * addressee and org admins, withdrawing for the asker. A run token never answers (RunTokenGuard).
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

        return $question->addressee_id === $user->id || Visibility::orgRole($user) === OrgRole::Admin
            ? Response::allow()
            : Response::deny(__('problem.detail.question_addressee_only'));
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
