<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Why a run was woken and whether it runs without a place to write (spec Agenten 6.2, 6.3, 11; WEBU-115). Old runs get
// the cause of their kind so the activity stays readable: `task` was assigned, `correction` and `conflict` came from the
// pull request, `comment` from a comment; a review has none. Reviews and comments were the light runs.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->json('causes')->nullable()->after('type');
            $table->boolean('light')->default(false)->after('causes');
        });

        $pr = '(select t.pr_number from agent_threads t where t.id = agent_runs.thread_id)';
        DB::table('agent_runs')->where('type', 'task')->update(['causes' => DB::raw("json_array(json_object('kind', 'assigned'))")]);
        DB::table('agent_runs')->where('type', 'correction')->update(['causes' => DB::raw(
            "json_array(json_object('kind', 'pull_request', 'reason', coalesce(json_unquote(json_extract(context, '$.source')), 'ci'), 'pr_number', {$pr}, 'head_sha', head_sha))"
        )]);
        DB::table('agent_runs')->where('type', 'conflict')->update(['causes' => DB::raw(
            "json_array(json_object('kind', 'pull_request', 'reason', 'conflict', 'pr_number', {$pr}, 'head_sha', head_sha))"
        )]);
        DB::table('agent_runs')->where('type', 'comment')->update(['causes' => DB::raw(
            "json_array(json_object('kind', 'comment', 'comment_ids', json_array(json_unquote(json_extract(context, '$.comment_id')))))"
        )]);
        DB::table('agent_runs')->whereNull('causes')->update(['causes' => '[]']);
        DB::table('agent_runs')->whereIn('type', ['review', 'comment'])->update(['light' => true]);

        Schema::table('agent_runs', function (Blueprint $table) {
            $table->json('causes')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->dropColumn(['causes', 'light']);
        });
    }
};
