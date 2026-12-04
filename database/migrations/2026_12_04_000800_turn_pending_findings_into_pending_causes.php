<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// What waits at a strand while its run works are causes (spec Agenten 4.2, 11, WEBU-120): `pending_findings`
// (`{source, head, text}` of CI or a review) becomes one entry `{cause, context, by}` of `pending_causes`.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_threads', fn (Blueprint $table) => $table->json('pending_causes')->nullable()->after('pending_findings'));

        foreach (DB::table('agent_threads')->whereNotNull('pending_findings')->get(['id', 'pr_number', 'pending_findings']) as $thread) {
            $old = json_decode((string) $thread->pending_findings, true);
            DB::table('agent_threads')->where('id', $thread->id)->update(['pending_causes' => json_encode([[
                'cause' => ['kind' => 'pull_request', 'reason' => $old['source'], 'pr_number' => $thread->pr_number, 'head_sha' => $old['head']],
                'context' => ['head_sha' => $old['head'], 'source' => $old['source'], 'findings' => $old['text']],
                'by' => 'werkbuch',
            ]])]);
        }

        Schema::table('agent_threads', fn (Blueprint $table) => $table->dropColumn('pending_findings'));
    }

    public function down(): void
    {
        Schema::table('agent_threads', function (Blueprint $table): void {
            $table->json('pending_findings')->nullable()->after('pending_causes');
            $table->dropColumn('pending_causes');
        });
    }
};
