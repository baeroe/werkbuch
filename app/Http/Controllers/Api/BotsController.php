<?php

namespace App\Http\Controllers\Api;

use App\Actions\Users\CreateBot;
use App\Actions\Users\GetBotProjects;
use App\Actions\Users\ListUsers;
use App\Actions\Users\SaveBotProjects;
use App\Http\Api\ApiList;
use App\Http\Api\Body;
use App\Http\Api\ListOf;
use App\Http\Controllers\Controller;
use App\Http\Resources\BotProjectsResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\OpenApi\AccountSchemas;
use App\Support\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The bots: their list, creating one and their projects (WEBU-273). Changing, deactivating and the role of a bot go through /users/{user}.
 */
final class BotsController extends Controller
{
    /**
     * The bots.
     */
    #[ListOf(ListUsers::class, 'botSpec')]
    public function index(Request $request): JsonResponse
    {
        return ApiList::respond(ListUsers::run(Actor::fromRequest($request), $request->query(), bots: true), UserResource::class);
    }

    /**
     * Create a bot (org admins).
     *
     * The bot answers to an active person: the one named in `owner_id`, by default the account that creates it.
     */
    #[Body(AccountSchemas::class, 'bot')]
    public function store(Request $request): JsonResponse
    {
        return (new UserResource(CreateBot::run(Actor::fromRequest($request), $request->all())))->response()->setStatusCode(201);
    }

    /**
     * Read the projects of a bot (org admins).
     *
     * `all`: the bot is in every project that is not archived, also in new and restored ones; otherwise `project_ids` are
     * its projects. Archived projects are not named.
     */
    public function projects(Request $request, User $user): BotProjectsResource
    {
        return new BotProjectsResource(GetBotProjects::run(Actor::fromRequest($request), $user));
    }

    /**
     * Set the projects of a bot (org admins).
     *
     * `all: true` makes the bot a member of every project that is not archived, also of the ones created or restored
     * later; `all: false` makes `project_ids` exactly its projects (an empty list: none). Every chosen project gives it
     * `role`. Archived projects stay as they are. A deactivated bot is 409 `disabled`.
     */
    #[Body(AccountSchemas::class, 'botProjects')]
    public function updateProjects(Request $request, User $user): BotProjectsResource
    {
        return new BotProjectsResource(SaveBotProjects::run(Actor::fromRequest($request), $user, $request->all()));
    }
}
