<?php

namespace App\Http\Controllers\Api;

use App\Actions\Automations\ListAutomations;
use App\Actions\Automations\SaveAutomation;
use App\Actions\Projects\GetProject;
use App\Http\Api\Body;
use App\Http\Controllers\Controller;
use App\Http\Resources\AutomationResource;
use App\Models\Project;
use App\OpenApi\CatalogSchemas;
use App\Support\Actor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The five automations of the organisation (spec 4.13, A346, WEBU-73): the list, always five, and switching one by its
 * key (a value of AutomationKey, anything else is a 404). Still under a project in the path until the routes move to
 * `/automations` (WEBU-75): the project only has to be one the account sees (GetProject), the automations hold for
 * every project.
 */
final class AutomationsController extends Controller
{
    /**
     * List the five automations of the organisation, also those never saved.
     */
    public function index(Request $request, Project $project): AnonymousResourceCollection
    {
        $actor = Actor::fromRequest($request);
        GetProject::run($actor, $project);

        return AutomationResource::collection(ListAutomations::run($actor));
    }

    /**
     * Switch an automation of the organisation and set its settings (org admins).
     */
    #[Body(CatalogSchemas::class, 'automation')]
    public function update(Request $request, Project $project, string $key): AutomationResource
    {
        $actor = Actor::fromRequest($request);
        GetProject::run($actor, $project);

        return new AutomationResource(SaveAutomation::run($actor, $key, $request->all()));
    }
}
