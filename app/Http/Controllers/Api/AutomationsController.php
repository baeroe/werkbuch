<?php

namespace App\Http\Controllers\Api;

use App\Actions\Automations\ListAutomations;
use App\Actions\Automations\SaveAutomation;
use App\Http\Api\Body;
use App\Http\Controllers\Controller;
use App\Http\Resources\AutomationResource;
use App\OpenApi\CatalogSchemas;
use App\Support\Actor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The five automations of the organisation (spec 4.13, A346, WEBU-73): the list, always five, and switching one by its
 * key (a value of AutomationKey, anything else is a 404). They hold for every project.
 */
final class AutomationsController extends Controller
{
    /**
     * List the five automations of the organisation, also those never saved.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        return AutomationResource::collection(ListAutomations::run(Actor::fromRequest($request)));
    }

    /**
     * Switch an automation of the organisation and set its settings (org admins).
     */
    #[Body(CatalogSchemas::class, 'automation')]
    public function update(Request $request, string $key): AutomationResource
    {
        return new AutomationResource(SaveAutomation::run(Actor::fromRequest($request), $key, $request->all()));
    }
}
