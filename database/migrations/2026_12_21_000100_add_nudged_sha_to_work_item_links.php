<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The head the sweep last nudged a quiet PR without a strand at (WEBU-223): one nudge per head.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_item_links', function (Blueprint $table) {
            $table->string('nudged_sha', 40)->nullable()->after('checks_loaded_at');
        });
    }

    public function down(): void
    {
        Schema::table('work_item_links', function (Blueprint $table) {
            $table->dropColumn('nudged_sha');
        });
    }
};
