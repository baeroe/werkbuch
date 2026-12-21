<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// one merge queue of a repo and base for the agents and Dependabot (WEBU-295): the commit of the base werkbuch made in the
// PR at its turn, and since when it waits for the agents of its repo
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dependabot_pull_requests', function (Blueprint $table) {
            $table->string('base_merge_sha', 40)->nullable()->after('held_sha');
            $table->timestamp('merge_queued_at')->nullable()->after('base_merge_sha');
        });
    }

    public function down(): void
    {
        Schema::table('dependabot_pull_requests', function (Blueprint $table) {
            $table->dropColumn(['base_merge_sha', 'merge_queued_at']);
        });
    }
};
