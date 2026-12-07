<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Skills proposed by agents (WEBU-168, spec Skills 5): a row of `skills` comes only with the approval, so nothing that
// reads skills (prompt, reading in a run, the tick in a project) can reach a text no org admin approved. A version of
// an approved proposal keeps the agent as author and names the person who approved it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skill_proposals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // null: a new skill named `name`
            $table->foreignUlid('skill_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 64);
            $table->text('description');
            // 20 000 characters of utf8mb4 do not fit `text` (64 KB)
            $table->mediumText('body');
            $table->text('reason');
            $table->string('status', 16);
            $table->foreignUlid('agent_run_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('work_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('proposed_by')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'name']);
        });

        Schema::table('skill_versions', function (Blueprint $table) {
            $table->foreignUlid('approved_by')->nullable()->after('author_id')->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('skill_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
        });
        Schema::dropIfExists('skill_proposals');
    }
};
