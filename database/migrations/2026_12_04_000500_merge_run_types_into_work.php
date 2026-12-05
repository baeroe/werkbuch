<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Two kinds of run, `work` and `review` (spec Agenten 6.1, 6.5, 11; WEBU-116). Runs of `task`, `correction`, `conflict`
// and `comment` become `work`, waiting ones included (their causes, from 2026_12_04_000400, keep what they were for);
// running ones run on and their result is taken. Own rules are kept: `work` is the own text of `task` (else the new
// standard) with the own texts of the other three below it under a heading; it may exceed the limit until it is saved
// again. Models and efforts of bots and projects: `task` becomes `work`, `review` stays, the rest goes. No event, as with
// the other changes of stored data in a migration; nothing to undo.
return new class extends Migration
{
    private const MERGED = ['task', 'correction', 'conflict', 'comment'];

    private const HEADINGS = [
        'en' => ['correction' => 'Working through findings', 'conflict' => 'Resolving conflicts', 'comment' => 'Answering a question'],
        'de' => ['correction' => 'Befunde abarbeiten', 'conflict' => 'Konflikte lösen', 'comment' => 'Eine Frage beantworten'],
    ];

    public function up(): void
    {
        DB::table('agent_runs')->whereIn('type', self::MERGED)->update(['type' => 'work']);

        $this->rules();

        foreach (['agent_configs', 'agent_project_settings'] as $table) {
            DB::table($table)->orderBy('id')->get(['id', 'models', 'efforts'])->each(function (object $row) use ($table): void {
                DB::table($table)->where('id', $row->id)->update([
                    'models' => json_encode((object) $this->keys($row->models)),
                    'efforts' => $row->efforts === null ? null : json_encode((object) $this->keys($row->efforts)),
                ]);
            });
        }
    }

    public function down(): void {}

    private function rules(): void
    {
        $own = DB::table('agent_rules')->whereIn('type', self::MERGED)->get()->keyBy('type');
        if ($own->isEmpty()) {
            return;
        }

        $locale = DB::table('organization')->value('locale') === 'de' ? 'de' : 'en';
        $task = $own->get('task');
        $body = $task !== null ? $task->body : trim((string) file_get_contents(resource_path("agents/rules/{$locale}/work.md")));
        foreach (['correction', 'conflict', 'comment'] as $type) {
            $rule = $own->get($type);
            if ($rule !== null) {
                $body .= "\n\n## ".self::HEADINGS[$locale][$type]."\n\n".$rule->body;
            }
        }

        $first = $task ?? $own->sortByDesc('updated_at')->firstOrFail();
        DB::table('agent_rules')->whereIn('type', self::MERGED)->delete();
        DB::table('agent_rules')->insert([
            'id' => strtolower((string) Str::ulid()),
            'type' => 'work',
            'body' => $body,
            'updated_by' => $first->updated_by,
            'created_at' => $first->created_at,
            'updated_at' => now(),
        ]);
    }

    /**
     * A map per kind of run with only `work` (from `task`) and `review`.
     *
     * @return array<string, mixed>
     */
    private function keys(?string $json): array
    {
        $map = (array) json_decode((string) $json, true);

        return array_filter(['work' => $map['task'] ?? null, 'review' => $map['review'] ?? null], fn (mixed $value) => $value !== null);
    }
};
