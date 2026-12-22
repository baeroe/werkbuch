<?php

use App\Actions\Links\HandHeldDependabotToManager;
use App\Actions\Links\SyncPullRequest;
use App\Support\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// since when werkbuch holds a Dependabot PR, for the situation of the manager (WEBU-303); the PRs held before go to him
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dependabot_pull_requests', function (Blueprint $table) {
            $table->timestamp('held_at')->nullable()->after('held_sha');
        });
        // the best there is for a PR held before: its row changed last then, or later in the merge queue
        DB::table('dependabot_pull_requests')->whereNotNull('held_reason')->update(['held_at' => DB::raw('updated_at')]);

        HandHeldDependabotToManager::run(Actor::automation(SyncPullRequest::REASON));
    }

    public function down(): void
    {
        Schema::table('dependabot_pull_requests', function (Blueprint $table) {
            $table->dropColumn('held_at');
        });
    }
};
