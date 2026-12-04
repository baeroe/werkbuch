<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The step „Korrektur“ goes (spec Agenten 7.1, 11, WEBU-126): after findings the agent moves the item back to `working`
// itself. Its key leaves `agent_states`; the state stays a plain state and the items in it stay where they are. No
// event, as with the other changes of stored data in a migration; nothing to undo.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('workflows')
            ->whereRaw("json_contains_path(agent_states, 'one', '$.correction')")
            ->update(['agent_states' => DB::raw("json_remove(agent_states, '$.correction')")]);
    }

    public function down(): void {}
};
