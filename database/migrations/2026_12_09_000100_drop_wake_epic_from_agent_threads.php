<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// `wake_epic` woke the epic strands of before 0.6.0 once (2026_12_04_000900_let_agents_lead_epics); an update from
// before 0.6 goes through 0.6.x first (WEBU-182), so every mark is used up and the sweep no longer reads it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->dropColumn('wake_epic');
        });
    }

    public function down(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->boolean('wake_epic')->default(false)->after('parent_thread_id');
        });
    }
};
