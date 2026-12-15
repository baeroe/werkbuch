<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The head the sweep last nudged a quiet strand at (WEBU-222): one nudge per head, a second quiet round goes to a person.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->string('nudged_sha', 40)->nullable()->after('pushed_at');
        });
    }

    public function down(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->dropColumn('nudged_sha');
        });
    }
};
