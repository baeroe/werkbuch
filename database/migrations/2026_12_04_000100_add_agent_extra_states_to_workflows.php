<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The states an agent may set beyond those of its steps and the start state (spec 5.3, WEBU-112): a list of state ids,
// empty until an org admin ticks one. No foreign keys: SaveWorkflow drops a state that goes from the list.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            $table->json('agent_extra_states')->nullable()->after('agent_states');
        });
    }

    public function down(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            $table->dropColumn('agent_extra_states');
        });
    }
};
