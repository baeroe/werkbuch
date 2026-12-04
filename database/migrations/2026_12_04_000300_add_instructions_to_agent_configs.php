<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The description of a bot in Markdown (spec Agenten 9.3, WEBU-114): the second layer of its prompts, empty is none.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_configs', function (Blueprint $table) {
            $table->mediumText('instructions')->nullable()->after('efforts');
        });
    }

    public function down(): void
    {
        Schema::table('agent_configs', function (Blueprint $table) {
            $table->dropColumn('instructions');
        });
    }
};
