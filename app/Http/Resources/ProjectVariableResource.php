<?php

namespace App\Http\Resources;

use App\Models\ProjectVariable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A variable of a project (WEBU-176): its name, never its value.
 *
 * @mixin ProjectVariable
 */
final class ProjectVariableResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ProjectVariable $variable */
        $variable = $this->resource;

        return ['name' => $variable->name];
    }
}
