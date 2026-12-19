<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// WEBU-254 (spec Klaus 8.2): the round of the manager (`manage`) belongs to no project; every other run keeps one.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->ulid('project_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('agent_runs')->whereNull('project_id')->delete();

        Schema::table('agent_runs', function (Blueprint $table) {
            $table->ulid('project_id')->nullable(false)->change();
        });
    }
};
