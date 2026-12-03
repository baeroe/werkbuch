<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Release tickets (WEBU-100, spec `2026-12-03-release-tickets-design.md`, A810): the setting and the state live on the
 * repo of the project (1:1, gone with it). `release_tickets` names every ticket werkbuch made (it finds them only there,
 * never by label or title) and outlives the repo; `release_relations` the `relates` relations werkbuch made for one, the
 * only ones it ever removes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            // `off`, `tags` or `branches`
            $table->string('release_mode', 16)->default('off')->after('guard_runs');
            $table->json('release_tag_patterns')->nullable()->after('release_mode');
            $table->string('release_branch', 255)->nullable()->after('release_tag_patterns');
            $table->foreignUlid('release_label_id')->nullable()->after('release_branch')->constrained('labels')->nullOnDelete();
            // the last released commit and its name (tag or date); null: take the current state without a release
            $table->string('released_sha', 64)->nullable()->after('release_label_id');
            $table->string('released_name', 255)->nullable()->after('released_sha');
            // the state before it, for the same tag set on another commit
            $table->string('released_previous_sha', 64)->nullable()->after('released_name');
            $table->foreignUlid('release_open_item_id')->nullable()->after('released_previous_sha')->constrained('work_items')->nullOnDelete();
            $table->foreignUlid('release_last_item_id')->nullable()->after('release_open_item_id')->constrained('work_items')->nullOnDelete();
            $table->timestamp('release_synced_at')->nullable()->after('release_last_item_id');
            $table->string('release_error', 500)->nullable()->after('release_synced_at');
        });

        Schema::create('release_tickets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('work_item_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('release_relations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('release_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('relation_id')->unique()->constrained('work_item_relations')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('release_relations');
        Schema::dropIfExists('release_tickets');
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropConstrainedForeignId('release_label_id');
            $table->dropConstrainedForeignId('release_open_item_id');
            $table->dropConstrainedForeignId('release_last_item_id');
            $table->dropColumn(['release_mode', 'release_tag_patterns', 'release_branch', 'released_sha', 'released_name', 'released_previous_sha', 'release_synced_at', 'release_error']);
        });
    }
};
