<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The other repos of the same installation a run of the project may read (WEBU-301): ULIDs of `github_repositories`.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->json('read_repository_ids')->nullable()->after('base_branch');
        });
    }

    public function down(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropColumn('read_repository_ids');
        });
    }
};
