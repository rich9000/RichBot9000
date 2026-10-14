<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_servers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('status')->default('active');
            $table->boolean('expose_tools')->default(true);
            $table->boolean('expose_prompts')->default(true);
            $table->boolean('expose_resources')->default(true);
            $table->timestamps();
        });

        Schema::create('mcp_server_assistant', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mcp_server_id')->constrained('mcp_servers')->cascadeOnDelete();
            $table->foreignId('assistant_id')->constrained('assistants')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['mcp_server_id', 'assistant_id']);
        });

        Schema::create('mcp_server_tool', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mcp_server_id')->constrained('mcp_servers')->cascadeOnDelete();
            $table->foreignId('tool_id')->constrained('tools')->cascadeOnDelete();
            $table->string('source')->default('extra');
            $table->foreignId('assistant_id')->nullable()->constrained('assistants')->nullOnDelete();
            $table->timestamps();
            $table->unique(['mcp_server_id', 'tool_id']);
        });

        Schema::create('mcp_server_resources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mcp_server_id')->constrained('mcp_servers')->cascadeOnDelete();
            $table->string('kind')->default('text');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('uri')->nullable();
            $table->string('mime')->nullable();
            $table->foreignId('page_note_id')->nullable()->constrained('page_notes')->nullOnDelete();
            $table->foreignId('media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->foreignId('tool_id')->nullable()->constrained('tools')->nullOnDelete();
            $table->text('url')->nullable();
            $table->longText('body')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_server_resources');
        Schema::dropIfExists('mcp_server_tool');
        Schema::dropIfExists('mcp_server_assistant');
        Schema::dropIfExists('mcp_servers');
    }
};
