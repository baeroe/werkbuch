<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// werkbuch brings the base into a PR behind it before it merges (WEBU-211); on, also for projects of before
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_project_settings', function (Blueprint $table) {
            $table->boolean('merge_up_to_date')->default(true)->after('merge_method');
        });
    }

    public function down(): void
    {
        Schema::table('agent_project_settings', fn (Blueprint $table) => $table->dropColumn('merge_up_to_date'));
    }
};
