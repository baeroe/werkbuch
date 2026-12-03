<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// the day until which an item stays out of the lists (WEBU-141); the index serves the morning run that ends deferrals
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_items', function (Blueprint $table) {
            $table->date('deferred_until')->nullable()->after('due_date');
            $table->index('deferred_until');
        });
    }

    public function down(): void
    {
        Schema::table('work_items', function (Blueprint $table) {
            $table->dropIndex(['deferred_until']);
            $table->dropColumn('deferred_until');
        });
    }
};
