<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// WEBU-187: a bot an org admin switched on wakes agents with its own token like an agent at another ticket; off for
// every account, so an update starts nothing new.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('wakes_agents')->default(false)->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('wakes_agents');
        });
    }
};
