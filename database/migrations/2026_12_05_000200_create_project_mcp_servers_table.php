<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The MCP servers a project switches on (WEBU-130, spec MCP-Server 5): one row per server and project, none by default.
// Deleting a server or a project takes its rows along by cascade.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_mcp_servers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('mcp_server_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['project_id', 'mcp_server_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_mcp_servers');
    }
};
