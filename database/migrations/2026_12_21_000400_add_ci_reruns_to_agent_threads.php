<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The workflow runs whose failed jobs an agent had started again (WEBU-238), a list of `{sha, run, attempt}`: GitHub
// starts jobs again only once the whole run finished, so werkbuch keeps a run that still runs (`attempt` null) and
// starts it when a check suite completed; until the new attempt finished, red CI of the commit wakes the agent no more.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->json('ci_reruns')->nullable()->after('pending_causes');
        });
    }

    public function down(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->dropColumn('ci_reruns');
        });
    }
};
