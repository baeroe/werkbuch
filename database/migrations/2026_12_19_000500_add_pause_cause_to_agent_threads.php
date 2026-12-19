<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Why PauseThread held a strand for its responsible person (WEBU-257, App\Domain\Agents\Hold): the manager starts
// again only what held for a passing or a GitHub reason, `unfinished` or `stuck`. Strands held before carry none and
// stay for a person.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->string('pause_cause', 16)->nullable()->after('pause_kind');
        });
    }

    public function down(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->dropColumn('pause_cause');
        });
    }
};
