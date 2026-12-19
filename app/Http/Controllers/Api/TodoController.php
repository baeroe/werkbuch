<?php

namespace App\Http\Controllers\Api;

use App\Actions\Todo\ListTodo;
use App\Http\Controllers\Controller;
use App\Http\Resources\TodoEntryResource;
use App\Support\Actor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * „Zu tun“ of the own account (WEBU-248): where the reader holds things up. Answering a question goes through
 * `POST /questions/{question}/answer`.
 */
final class TodoController extends Controller
{
    /**
     * List what waits for the own account.
     *
     * `{data: TodoEntry[]}`, without a page: open questions to the reader (`question`), then open items an agent of the
     * reader gave back (`returned`; none while the organization has a manager, whose rounds take them first), each
     * oldest first. A bot has none.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        return TodoEntryResource::collection(ListTodo::run(Actor::fromRequest($request)));
    }
}
