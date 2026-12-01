<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A comment of a person steers the code run of the agent that runs at its item (WEBU-95, A808): `steer_run_id` names
 * the run it was handed to (once for each comment), `steered_at` when the runner confirmed it wrote the comment into
 * the session. A comment handed to a run that ended unconfirmed becomes a correction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->foreignUlid('steer_run_id')->nullable()->after('refusal_noted_at')->constrained('agent_runs')->nullOnDelete();
            $table->timestamp('steered_at', 6)->nullable()->after('steer_run_id');
        });
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('steer_run_id');
            $table->dropColumn('steered_at');
        });
    }
};
