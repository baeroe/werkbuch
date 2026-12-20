<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// How a project in the release mode `tags` prepares a release before its tag (WEBU-264, spec Zu tun 9): `tag` none,
// `pull_request` a release PR first. Every existing link takes `tag`.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->string('release_prepare', 16)->default('tag')->after('release_branch');
        });
    }

    public function down(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropColumn('release_prepare');
        });
    }
};
