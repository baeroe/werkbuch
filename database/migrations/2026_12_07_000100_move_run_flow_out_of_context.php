<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// What steers the flow of a run leaves the context the prompt reads (WEBU-161): `start_head`, `superseded`, `person` and
// `pending_causes` go to `agent_runs.flow`; `kept` (a cause waited at a strand for a run that pushed nothing) moves from
// the context of a waiting cause to the cause, the copies runs kept of it go (nothing read them).
return new class extends Migration
{
    private const FLOW = ['start_head', 'superseded', 'person', 'pending_causes'];

    public function up(): void
    {
        Schema::table('agent_runs', fn (Blueprint $table) => $table->json('flow')->nullable()->after('context'));

        $this->rewrite('agent_runs', 'context', function (stdClass $run): array {
            $context = $this->decode($run->context);
            $flow = array_intersect_key($context, array_flip(self::FLOW));
            $flow['pending_causes'] = array_map($this->keptOut(...), array_values($flow['pending_causes'] ?? []));

            return ['context' => array_diff_key($context, array_flip([...self::FLOW, 'kept'])), 'flow' => $flow];
        });
        $this->rewrite('agent_threads', 'pending_causes', fn (stdClass $thread) => ['pending_causes' => array_map($this->keptOut(...), $this->decode($thread->pending_causes))]);
    }

    public function down(): void
    {
        $this->rewrite('agent_runs', 'flow', function (stdClass $run): array {
            $flow = $this->decode($run->flow);
            $flow['pending_causes'] = array_map($this->keptIn(...), array_values($flow['pending_causes'] ?? []));
            // the context named a switch only once it was on
            $flow = array_filter($flow, fn (mixed $value, string $key) => $key === 'start_head' || ($value !== false && $value !== []), ARRAY_FILTER_USE_BOTH);

            return ['context' => [...$this->decode($run->context), ...$flow], 'flow' => null];
        });
        $this->rewrite('agent_threads', 'pending_causes', fn (stdClass $thread) => ['pending_causes' => array_map($this->keptIn(...), $this->decode($thread->pending_causes))]);

        Schema::table('agent_runs', fn (Blueprint $table) => $table->dropColumn('flow'));
    }

    /**
     * Each row with a value in `$column` gets the columns `$change` answers for it.
     *
     * @param  Closure(stdClass): array<string, mixed>  $change
     */
    private function rewrite(string $table, string $column, Closure $change): void
    {
        DB::table($table)->whereNotNull($column)->orderBy('id')->chunkById(500, function ($rows) use ($table, $change) {
            foreach ($rows as $row) {
                DB::table($table)->where('id', $row->id)->update(array_map(fn (mixed $value) => $value === null ? null : json_encode($value), $change($row)));
            }
        });
    }

    /** @return array<mixed> */
    private function decode(mixed $json): array
    {
        return (array) json_decode((string) $json, true);
    }

    /**
     * @param  array<mixed>  $entry
     * @return array<mixed>
     */
    private function keptOut(array $entry): array
    {
        $kept = ($entry['context']['kept'] ?? false) === true;
        unset($entry['context']['kept']);

        return $kept ? [...$entry, 'kept' => true] : $entry;
    }

    /**
     * @param  array<mixed>  $entry
     * @return array<mixed>
     */
    private function keptIn(array $entry): array
    {
        if (($entry['kept'] ?? false) === true) {
            $entry['context']['kept'] = true;
        }
        unset($entry['kept']);

        return $entry;
    }
};
