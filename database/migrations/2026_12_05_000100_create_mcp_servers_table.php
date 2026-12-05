<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The MCP servers of the organization (WEBU-128, spec MCP-Server 4): HTTP (`url`, `headers`) or local (`command`, `args`,
// `env`). Address, headers, arguments and variables are encrypted with APP_KEY; `host` and `value_names` (the names of
// the headers or variables, in their order) are what everybody else sees and what events record.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_servers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 60);
            $table->string('slug', 32)->unique();
            $table->string('kind', 8);
            $table->text('url')->nullable();
            $table->string('host')->nullable();
            $table->text('headers')->nullable();
            $table->string('command')->nullable();
            $table->text('args')->nullable();
            $table->text('env')->nullable();
            $table->json('value_names');
            $table->boolean('active');
            $table->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_servers');
    }
};
