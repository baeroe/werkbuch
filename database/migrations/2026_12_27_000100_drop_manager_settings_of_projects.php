<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// the manager keeps the backlog of every project, and a developer bot waits with at most `ManagerRounds::MAX_WAITING`
// items not yet started (WEBU-328): neither is a setting of a project any more
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_project_settings', function (Blueprint $table) {
            $table->dropColumn(['manager_backlog', 'manager_max_waiting']);
        });
    }

    public function down(): void
    {
        Schema::table('agent_project_settings', function (Blueprint $table) {
            $table->boolean('manager_backlog')->default(true)->after('ticket_base_ci');
            $table->unsignedTinyInteger('manager_max_waiting')->default(5)->after('manager_backlog');
        });
    }
};
