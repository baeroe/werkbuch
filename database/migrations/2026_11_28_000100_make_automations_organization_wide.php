<?php

use App\Domain\Automations\AutomationKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// The automations hold for the whole organisation (WEBU-73): one row per key instead of one per project and key. A key
// is on when it was on in a project that is neither archived nor being deleted (a project without a row counts as its
// key starts, link_references on); its days are the most any project waited (careful when archiving and closing). A key
// no project ever saved keeps no row (it reads as it starts). `state_id` of Auto-Close goes: the night takes the first
// Canceled state of the workflow of each project. `down()` gives every project the row of the organisation again, with
// the first Canceled state of its workflow (Auto-Close off in a workflow without one).
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('automations')->get();
        $live = DB::table('projects')->whereNull('archived_at')->whereNull('deleting_at')->pluck('id')->all();
        $merged = [];

        foreach (AutomationKey::cases() as $key) {
            $own = $rows->where('key', $key->value);
            if ($own->isEmpty()) {
                continue;
            }

            $byProject = $own->keyBy('project_id');
            $enabled = false;
            foreach ($live as $projectId) {
                $row = $byProject->get($projectId);
                $enabled = $enabled || ($row === null ? $key->enabledByDefault() : (bool) $row->enabled);
            }

            $settings = [];
            if (array_key_exists('days', $key->defaults())) {
                $days = $own->map(fn (object $row) => json_decode($row->settings, true)['days'] ?? null)->filter(fn (mixed $d) => is_int($d))->max();
                $settings['days'] = $days ?? $key->defaults()['days'];
            }

            $merged[] = ['id' => strtolower((string) Str::ulid()), 'key' => $key->value, 'enabled' => $enabled,
                'settings' => json_encode((object) $settings, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()];
        }

        Schema::table('automations', function (Blueprint $table) {
            $table->dropForeign(['project_id']);
            $table->dropUnique(['project_id', 'key']);
        });
        DB::table('automations')->delete();
        Schema::table('automations', function (Blueprint $table) {
            $table->dropColumn('project_id');
            $table->unique('key');
        });
        DB::table('automations')->insert($merged);
    }

    public function down(): void
    {
        $rows = DB::table('automations')->get();
        $projects = DB::table('projects')->get(['id', 'workflow_id']);

        Schema::table('automations', function (Blueprint $table) {
            $table->dropUnique(['key']);
        });
        DB::table('automations')->delete();
        Schema::table('automations', function (Blueprint $table) {
            $table->foreignUlid('project_id')->after('id')->constrained()->cascadeOnDelete();
            $table->unique(['project_id', 'key']);
        });

        $restored = [];
        foreach ($projects as $project) {
            $canceled = DB::table('workflow_states')->where('workflow_id', $project->workflow_id)->where('category', 'canceled')
                ->orderBy('position')->orderBy('id')->value('id');

            foreach ($rows as $row) {
                $settings = json_decode($row->settings, true);
                $autoClose = $row->key === AutomationKey::AutoClose->value;
                if ($autoClose) {
                    $settings['state_id'] = $canceled;
                }

                $restored[] = ['id' => strtolower((string) Str::ulid()), 'project_id' => $project->id, 'key' => $row->key,
                    'enabled' => (bool) $row->enabled && (! $autoClose || $canceled !== null),
                    'settings' => json_encode((object) $settings, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()];
            }
        }

        foreach (array_chunk($restored, 1000) as $chunk) {
            DB::table('automations')->insert($chunk);
        }
    }
};
