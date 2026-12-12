<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// werkbuch takes Dependabot PRs as items and merges them on green CI, per project, off by default (WEBU-215)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_project_settings', function (Blueprint $table) {
            $table->boolean('merge_dependabot')->default(false)->after('merge_up_to_date');
        });

        Schema::create('dependabot_pull_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('work_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('repository_github_id');
            $table->unsignedInteger('number');
            $table->string('status', 16);
            $table->string('held_reason', 16)->nullable();
            $table->char('held_sha', 40)->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'repository_github_id', 'number'], 'dependabot_prs_unique');
            $table->index(['repository_github_id', 'number'], 'dependabot_prs_pr');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dependabot_pull_requests');
        Schema::table('agent_project_settings', fn (Blueprint $table) => $table->dropColumn('merge_dependabot'));
    }
};
