<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// red CI on the base branch becomes a ticket, per project, off by default (WEBU-221)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_project_settings', function (Blueprint $table) {
            $table->boolean('ticket_base_ci')->default(false)->after('merge_dependabot');
        });

        Schema::create('base_ci_failures', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('work_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('repository_github_id');
            $table->char('sha', 40);
            $table->timestamps();

            $table->unique(['project_id', 'sha'], 'base_ci_failures_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('base_ci_failures');
        Schema::table('agent_project_settings', fn (Blueprint $table) => $table->dropColumn('ticket_base_ci'));
    }
};
