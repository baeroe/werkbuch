<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// corrections may start a new session instead of resuming the one of the strand (WEBU-109); off as before
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_project_settings', function (Blueprint $table) {
            $table->boolean('fresh_correction_session')->default(false)->after('max_conflicts');
        });
    }

    public function down(): void
    {
        Schema::table('agent_project_settings', fn (Blueprint $table) => $table->dropColumn('fresh_correction_session'));
    }
};
