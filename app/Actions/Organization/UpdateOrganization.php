<?php

namespace App\Actions\Organization;

use App\Access\Authorize;
use App\Actions\Templates\RescheduleTemplates;
use App\Enums\Locale;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Models\Organization;
use App\Support\Actor;
use App\Support\Ids;
use App\Support\ImageInput;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Changes name, language, time zone, first day of the week, logo, the minutes between two rounds of the manager and the
 * project for bugs of werkbuch itself (any project that is not archived, `null` none; spec Klaus 8.2, 8.3) of the organization (org admins). Only the fields
 * the input names change; the event `organization.updated` lists what really changed, and nothing changed means no
 * event and no write. A new time zone makes every schedule of a template count anew from now (RescheduleTemplates,
 * in the same transaction: a run waiting on the shared lock of the organisation counts in the new zone, K3).
 */
final class UpdateOrganization
{
    use AsAction;

    /** The keys of the input the action reads (the document names exactly these, K15); the rest is ignored. */
    public const FIELDS = ['name', 'locale', 'timezone', 'week_start', 'logo_url', 'manager_interval', 'werkbuch_project_id'];

    public const INTERVAL_MIN = 5;

    public const INTERVAL_MAX = 1440;

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function handle(Actor $actor, array $input): Organization
    {
        // a copy, so a failed change leaves the organization of the request as it was
        $organization = Organization::query()->sole();
        Authorize::check($actor, 'update', $organization);

        if (is_string($input['name'] ?? null)) {
            $input['name'] = trim($input['name']);
        }

        if (is_string($input['werkbuch_project_id'] ?? null)) {
            $input['werkbuch_project_id'] = Ids::normalize($input['werkbuch_project_id']);
        }

        $logo = ImageInput::url($organization, 'logo');

        $valid = Validator::make($input, [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'locale' => ['sometimes', 'required', Rule::in(Locale::values())],
            'timezone' => ['sometimes', 'required', 'string', 'timezone:all'],
            'week_start' => ['sometimes', 'required', 'integer', Rule::in([0, 1])],
            'logo_url' => ['sometimes', ...ImageInput::rules($logo)],
            'manager_interval' => ['sometimes', 'required', 'integer', 'between:'.self::INTERVAL_MIN.','.self::INTERVAL_MAX],
            'werkbuch_project_id' => ['sometimes', 'nullable', 'string', 'ulid', Rule::exists('projects', 'id')->whereNull('archived_at')],
        ], [
            ...ImageInput::messages('logo_url'),
            'name.required' => __('field.name.required'),
            'name.string' => __('field.name.invalid'),
            'name.max' => __('field.name.max'),
            'locale.required' => __('field.locale.unknown'),
            'locale.in' => __('field.locale.unknown'),
            'timezone.required' => __('field.timezone.unknown'),
            'timezone.string' => __('field.timezone.unknown'),
            'timezone.timezone' => __('field.timezone.unknown'),
            'week_start.required' => __('field.week_start.invalid'),
            'week_start.integer' => __('field.week_start.invalid'),
            'week_start.in' => __('field.week_start.invalid'),
            'manager_interval' => __('field.manager_interval.invalid', ['min' => self::INTERVAL_MIN, 'max' => self::INTERVAL_MAX]),
            'werkbuch_project_id' => __('field.werkbuch_project_id.invalid'),
        ])->validate();

        $current = [
            'name' => $organization->name,
            'locale' => $organization->locale->value,
            'timezone' => $organization->timezone,
            'week_start' => $organization->week_start,
            'manager_interval' => $organization->manager_interval,
            'werkbuch_project_id' => $organization->werkbuch_project_id,
        ];

        $changes = [];

        foreach ($current as $field => $old) {
            if (! array_key_exists($field, $valid)) {
                continue;
            }

            $new = in_array($field, ['week_start', 'manager_interval'], true) ? (int) $valid[$field] : $valid[$field];

            if ($new !== $old) {
                $changes[$field] = ['old' => $old, 'new' => $new];
            }
        }

        $changed = DB::transaction(function () use ($actor, $organization, $valid, $logo, $changes): bool {
            if (array_key_exists('logo_url', $valid)) {
                $changes += array_filter(['logo_url' => ImageInput::apply($organization, 'logo', $valid['logo_url'], $logo)]);
            }

            if ($changes === []) {
                return false;
            }

            $organization->update(array_map(fn (array $change) => $change['new'], array_diff_key($changes, ['logo_url' => true])));
            EventRecorder::record(EventType::OrganizationUpdated, $actor, $organization, null, $changes);
            if (isset($changes['timezone'])) {
                // the schedules count anew on the new calendar, from now (A339)
                RescheduleTemplates::run($actor, $changes['timezone']['new']);
            }

            return true;
        });

        if (! $changed) {
            return Organization::current();
        }

        // the rest of the request (shared props, the language) sees the new state
        app()->instance(Organization::class, $organization->refresh());

        return $organization;
    }
}
