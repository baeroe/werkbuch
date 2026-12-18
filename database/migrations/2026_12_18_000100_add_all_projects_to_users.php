<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// WEBU-273: the projects of a bot are kept at the bot; with `all_projects` it is a member of every project that is not
// archived, also of new and restored ones, with `projects_role`. Off for every account: a bot keeps the projects it has.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('all_projects')->default(false)->after('wakes_agents');
            $table->string('projects_role', 20)->default('member')->after('all_projects');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['all_projects', 'projects_role']);
        });
    }
};
