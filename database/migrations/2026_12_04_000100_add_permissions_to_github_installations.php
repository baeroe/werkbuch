<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// the permissions the owner accepted for an installation (WEBU-142): tokens ask `workflows: write` only when it has it
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('github_installations', function (Blueprint $table) {
            $table->json('permissions')->nullable()->after('repository_selection');
        });
    }

    public function down(): void
    {
        Schema::table('github_installations', function (Blueprint $table) {
            $table->dropColumn('permissions');
        });
    }
};
