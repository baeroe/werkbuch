<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The skills of the organization (WEBU-166, spec Skills 4): the valid state on `skills` (read by lists and prompts
// without a join), every saved state of description and text in `skill_versions`, the valid one included.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skills', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 64)->unique();
            $table->text('description');
            // 20 000 characters of utf8mb4 do not fit `text` (64 KB)
            $table->mediumText('body');
            $table->boolean('active');
            $table->unsignedInteger('version');
            $table->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('skill_versions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('skill_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->text('description');
            $table->mediumText('body');
            $table->foreignUlid('author_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['skill_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skill_versions');
        Schema::dropIfExists('skills');
    }
};
