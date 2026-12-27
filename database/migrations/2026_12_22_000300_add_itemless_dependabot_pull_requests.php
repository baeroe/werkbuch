<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// a Dependabot PR becomes an item only once werkbuch holds it (WEBU-305): until then its row and its link have none; the
// release ticket names the merged ones without an item in one comment of werkbuch
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dependabot_pull_requests', function (Blueprint $table) {
            $table->ulid('work_item_id')->nullable()->change();
        });
        Schema::table('work_item_links', function (Blueprint $table) {
            $table->ulid('work_item_id')->nullable()->change();
        });
        Schema::table('release_tickets', function (Blueprint $table) {
            $table->foreignUlid('updates_comment_id')->nullable()->after('work_item_id')->constrained('comments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // `work_item_id` stays nullable in both tables: the links and rows without an item would not fit the column before
        Schema::table('release_tickets', fn (Blueprint $table) => $table->dropConstrainedForeignId('updates_comment_id'));
    }
};
