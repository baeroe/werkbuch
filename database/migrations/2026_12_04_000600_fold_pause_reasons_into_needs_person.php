<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// A strand pauses only for the guard, for GitHub disconnected or for a person (spec Agenten 7.4, 11, WEBU-125): the old
// reasons `brake`, `no_change`, `reassigned` and `canceled` become `needs_person`. The strands stay paused, so nothing
// starts or merges through the update; a person gives the item back. No event; no way back (the upgrading notes of 0.6.0 name it).
return new class extends Migration
{
    public function up(): void
    {
        DB::table('agent_threads')->where('status', 'paused')->whereIn('pause_reason', ['brake', 'no_change', 'reassigned', 'canceled'])
            ->update(['pause_reason' => 'needs_person']);
    }

    public function down(): void
    {
        throw new RuntimeException('2026_12_04_000600_fold_pause_reasons_into_needs_person has no way back: restore the backup from before 0.6.0 (https://werkbuch.dev/en/upgrading).');
    }
};
