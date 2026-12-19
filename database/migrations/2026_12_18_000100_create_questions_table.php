<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Questions at work items (WEBU-244, spec Zu tun 6.4): one asker (a person, a bot, or werkbuch itself: null) asks one
// person. A question goes with its item (cascade), accounts stay (they are never deleted), the run of an agent may go.
// With microseconds, as comments: the activity mixes them with events by their moment. `options` and `input` are the form of the answer; `value` is never a secret (WEBU-245 sends those to a variable).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('questions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('work_item_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('asked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUlid('addressee_id')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('run_id')->nullable()->constrained('agent_runs')->nullOnDelete();
            $table->string('summary', 500);
            $table->json('background')->nullable();
            $table->json('options')->nullable();
            $table->json('input')->nullable();
            $table->string('state', 16)->default('open');
            $table->string('option_id', 32)->nullable();
            $table->text('value')->nullable();
            $table->text('note')->nullable();
            $table->foreignUlid('answered_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('answered_at', 6)->nullable();
            $table->timestamp('withdrawn_at', 6)->nullable();
            $table->timestamps(6);

            // the questions of an item, oldest first (ListQuestions), and the open ones of a person (Zu tun)
            $table->index(['work_item_id', 'created_at', 'id']);
            $table->index(['addressee_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('questions');
    }
};
