<?php

use App\Actions\Links\HandHeldDependabotToManager;
use App\Actions\Links\SyncPullRequest;
use App\Support\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// what the commits of a held major update name (WEBU-304); a major held before holds its head now, and goes to the manager
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dependabot_pull_requests', function (Blueprint $table) {
            $table->char('held_updates', 64)->nullable()->after('held_at');
        });
        DB::table('dependabot_pull_requests as d')
            ->join('work_item_links as l', fn ($join) => $join->on('l.work_item_id', '=', 'd.work_item_id')->on('l.repository_github_id', '=', 'd.repository_github_id')->on('l.number', '=', 'd.number'))
            ->where('d.status', 'open')->whereIn('d.held_reason', ['major', 'unknown'])->whereNull('d.held_sha')->where('l.state', 'open')
            ->update(['d.held_sha' => DB::raw('l.head_sha')]);

        HandHeldDependabotToManager::run(Actor::automation(SyncPullRequest::REASON));
    }

    public function down(): void
    {
        Schema::table('dependabot_pull_requests', function (Blueprint $table) {
            $table->dropColumn('held_updates');
        });
    }
};
