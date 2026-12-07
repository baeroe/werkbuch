<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The variables of a project for the setup and stop commands of a worktree (WEBU-176, spec Projekt-Variablen 4): a name
// compared byte by byte (`FOO` and `foo` are two variables of a shell), the value encrypted with APP_KEY. Deleting the
// project takes its rows along by cascade.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_variables', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->string('name', 64)->charset('ascii')->collation('ascii_bin');
            $table->text('value');
            $table->timestamps();

            $table->unique(['project_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_variables');
    }
};
