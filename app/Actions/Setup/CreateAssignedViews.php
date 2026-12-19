<?php

namespace App\Actions\Setup;

use App\Actions\Favorites\ToggleFavorite;
use App\Actions\Views\SaveView;
use App\Enums\AccountType;
use App\Models\User;
use App\Models\View;
use App\Support\Actor;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The view „Mir zugewiesen“ for every active person (WEBU-250, spec Zu tun 7.3): when „Meine Items“ went, the update
 * gave each person what that list showed, as an own view with a star. Runs from its migration once; a person who
 * already has an own view with this filter is passed over, so a second run creates nothing. Bots get none, and neither
 * do deactivated people (they may not create views). People who come later start on the dashboard and get none.
 */
final class CreateAssignedViews
{
    use AsAction;

    /** The open items assigned to the reader, as „Meine Items“ had them (`presetState('my')` of viewState.ts). */
    public const FILTER = ['version' => 1, 'conditions' => [
        ['field' => 'assignee', 'op' => 'is', 'value' => 'me'],
        ['field' => 'state_category', 'op' => 'in', 'value' => ['backlog', 'unstarted', 'started']],
    ]];

    /** By category and priority, without the assignee: every item is the reader's. */
    private const DISPLAY = [
        'group_by' => 'category',
        'sort' => ['field' => 'priority', 'direction' => 'asc'],
        'fields' => ['key', 'state', 'priority', 'labels', 'due_date'],
        'show_sub_items' => true,
    ];

    /** How many views it created. */
    public function handle(): int
    {
        $created = 0;

        User::query()->where('type', AccountType::Person)->whereNull('disabled_at')->orderBy('id')
            ->each(function (User $person) use (&$created): void {
                if (View::query()->where('created_by', $person->id)->get()->contains(fn (View $view) => $view->filter === self::FILTER)) {
                    return;
                }

                $actor = Actor::system($person, 'assigned_view');
                $view = SaveView::run($actor, [
                    'name' => __('views.assigned_to_me', [], $person->preferredLocale()),
                    'icon' => 'user-round-check',
                    'filter' => self::FILTER,
                    'display' => self::DISPLAY,
                ]);
                ToggleFavorite::run($actor, ['kind' => 'view', 'id' => $view->id]);
                $created++;
            });

        return $created;
    }
}
