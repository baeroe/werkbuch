<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// WEBU-253 (spec Klaus 8.1, 8.2, 8.3, 8.5): the role of a bot (at most one manager), the interval of its round and the
// project for bugs of werkbuch itself in the organization, and per project whether the manager keeps its backlog and
// how many items not yet started a developer bot may wait with. Every bot stays a developer, every project off.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_configs', function (Blueprint $table) {
            $table->string('role', 20)->default('developer')->after('enabled');
        });

        Schema::table('organization', function (Blueprint $table) {
            $table->unsignedSmallInteger('manager_interval')->default(15)->after('week_start');
            $table->foreignUlid('werkbuch_project_id')->nullable()->after('manager_interval')->constrained('projects')->nullOnDelete();
        });

        Schema::table('agent_project_settings', function (Blueprint $table) {
            $table->boolean('manager_backlog')->default(false)->after('ticket_base_ci');
            $table->unsignedTinyInteger('manager_max_waiting')->default(5)->after('manager_backlog');
        });
    }

    public function down(): void
    {
        Schema::table('agent_project_settings', function (Blueprint $table) {
            $table->dropColumn(['manager_backlog', 'manager_max_waiting']);
        });

        Schema::table('organization', function (Blueprint $table) {
            $table->dropConstrainedForeignId('werkbuch_project_id');
            $table->dropColumn('manager_interval');
        });

        Schema::table('agent_configs', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};
