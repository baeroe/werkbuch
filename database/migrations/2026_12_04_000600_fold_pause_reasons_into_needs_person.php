<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// A strand pauses only for the guard, for GitHub disconnected or for a person (spec Agenten 7.4, 11, WEBU-125): the old
// reasons `brake`, `no_change`, `reassigned` and `canceled` become `needs_person`. The strands stay paused, so nothing
// starts or merges through the update; a person gives the item back. No event; nothing to undo.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('agent_threads')->where('status', 'paused')->whereIn('pause_reason', ['brake', 'no_change', 'reassigned', 'canceled'])
            ->update(['pause_reason' => 'needs_person']);
    }

    public function down(): void {}
};
