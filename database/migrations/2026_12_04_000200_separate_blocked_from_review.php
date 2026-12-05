<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// `blocked` and `review` need different states (spec 5.3, 11, WEBU-112, changes A791): where the step `blocked` lies on
// the state of `review`, it goes. No event, as with the other changes of stored data in a migration; nothing to undo.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('workflows')
            ->whereRaw("json_value(agent_states, '$.blocked') is not null")
            ->whereRaw("json_value(agent_states, '$.blocked') = json_value(agent_states, '$.review')")
            ->update(['agent_states' => DB::raw("json_set(agent_states, '$.blocked', null)")]);
    }

    public function down(): void {}
};
