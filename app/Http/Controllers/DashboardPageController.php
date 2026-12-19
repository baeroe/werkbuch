<?php

namespace App\Http\Controllers;

use App\Actions\Agents\ListAgentActivity;
use App\Http\Resources\AgentActivityResource;
use App\Support\Actor;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The dashboard, the start page (`/`, WEBU-249, spec Zu tun 7.2): „Zu tun“ loads itself over the API (`GET /todo`), the
 * block „Agenten“ comes as the prop `agents`, which the page asks for again (partial reload) when a run or an item changes.
 */
final class DashboardPageController extends Controller
{
    public function __invoke(Request $request): Response
    {
        return Inertia::render('Dashboard/Index', [
            'agents' => fn () => AgentActivityResource::collection(ListAgentActivity::run(Actor::fromRequest($request)))->resolve($request),
        ]);
    }
}
