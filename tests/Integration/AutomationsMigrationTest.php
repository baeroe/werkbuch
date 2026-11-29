<?php

use App\Domain\Automations\AutomationKey;
use App\Domain\Workflow\StateCategory;
use App\Models\Project;
use App\Models\Workflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The migration 2026_11_28_000100_make_automations_organization_wide (WEBU-73), rolled back and run again on the
 * migrations of the test (K4): the rows per project become one per key. A key is on when a project that is neither
 * archived nor being deleted had it on (a project without a row as its key starts); its days are the most any project
 * waited; a key nobody saved keeps no row. The way back gives every project the row of the organisation again.
 */

const AUTOMATIONS_MIGRATION = 'database/migrations/2026_11_28_000100_make_automations_organization_wide.php';

/** A row of the old table (per project). */
$row = function (Project $project, string $key, bool $enabled, array $settings = []): void {
    DB::table('automations')->insert(['id' => strtolower((string) Str::ulid()), 'project_id' => $project->id, 'key' => $key,
        'enabled' => $enabled, 'settings' => json_encode((object) $settings), 'created_at' => now(), 'updated_at' => now()]);
};

/** The rows of the new table: key → [enabled, settings]. */
$merged = fn (): array => DB::table('automations')->orderBy('key')->get()
    ->mapWithKeys(fn (object $r) => [$r->key => [(bool) $r->enabled, json_decode($r->settings, true)]])->all();

it('merges the rows of the projects into one per key', function () use ($row, $merged) {
    $web = Project::factory()->create();
    $app = Project::factory()->create();
    $archived = Project::factory()->create(['archived_at' => now()]);
    $deleting = Project::factory()->create(['deleting_at' => now()]);

    $this->artisan('migrate:rollback', ['--path' => AUTOMATIONS_MIGRATION])->assertSuccessful();
    // on in one live project, off in the other; the days are the most of any project
    $row($web, 'auto_archive', true, ['days' => 30]);
    $row($app, 'auto_archive', false, ['days' => 60]);
    // on only in an archived project and one being deleted: off
    $row($archived, 'auto_close', true, ['days' => 200, 'state_id' => null]);
    $row($deleting, 'auto_close', true, ['days' => 10, 'state_id' => null]);
    $row($web, 'auto_close', false, ['days' => 90, 'state_id' => null]);
    // off in every project with a row, but APP has none: it starts on
    $row($web, 'link_references', false);
    // nobody saved close_parent and assign_on_start
    $this->artisan('migrate')->assertSuccessful();

    expect($merged())->toBe([
        'auto_archive' => [true, ['days' => 60]],
        'auto_close' => [false, ['days' => 200]],
        'link_references' => [true, []],
    ])
        ->and(DB::getSchemaBuilder()->hasColumn('automations', 'project_id'))->toBeFalse();
});

it('gives every project the rows of the organisation on the way back, Auto-Close into its first Canceled state', function () use ($merged) {
    $web = Project::factory()->create();
    $bare = Workflow::factory()->create();
    $plain = Project::factory()->create(['workflow_id' => $bare->id]);
    $cancelled = (string) DB::table('workflow_states')->where('workflow_id', $web->workflow_id)->where('category', StateCategory::Canceled->value)
        ->orderBy('position')->orderBy('id')->value('id');
    automation(AutomationKey::AutoClose, true, ['days' => 45]);
    automation(AutomationKey::CloseParent);

    // twice: the way back and forth works on a table it went through before
    foreach ([1, 2] as $round) {
        $this->artisan('migrate:rollback', ['--path' => AUTOMATIONS_MIGRATION])->assertSuccessful();

        $rows = DB::table('automations')->get()->mapWithKeys(fn (object $r) => ["{$r->project_id} {$r->key}" => [(bool) $r->enabled, json_decode($r->settings, true)]])->all();
        expect($rows)->toEqual([
            "{$web->id} auto_close" => [true, ['days' => 45, 'state_id' => $cancelled]],
            "{$web->id} close_parent" => [true, []],
            "{$plain->id} auto_close" => [false, ['days' => 45, 'state_id' => null]],
            "{$plain->id} close_parent" => [true, []],
        ], "rolled back, round {$round}");

        $this->artisan('migrate')->assertSuccessful();
        expect($merged())->toBe([
            'auto_close' => [true, ['days' => 45]],
            'close_parent' => [true, []],
        ], "migrated, round {$round}");
    }
});
