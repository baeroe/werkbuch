<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// the merge queue of a repo and base (WEBU-225): since when a strand waits, the commit of the base werkbuch made at its
// turn, and the base a conflict met last (a conflict at a new base counts anew against `max_conflicts`)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->timestamp('merge_queued_at')->nullable()->after('merge_sha');
            $table->string('base_merge_sha', 40)->nullable()->after('merge_queued_at');
            $table->string('conflict_base_sha', 40)->nullable()->after('conflicts');
        });
    }

    public function down(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->dropColumn(['merge_queued_at', 'base_merge_sha', 'conflict_base_sha']);
        });
    }
};
