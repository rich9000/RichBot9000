<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('skill_tool')) {
            Schema::create('skill_tool', function (Blueprint $table) {
                $table->id();
                $table->foreignId('skill_id')->constrained('skills')->cascadeOnDelete();
                $table->foreignId('tool_id')->constrained('tools')->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['skill_id', 'tool_id']);
            });
        }

        Schema::table('skills', function (Blueprint $table) {
            if (! Schema::hasColumn('skills', 'lend_tools_to_public')) {
                $table->boolean('lend_tools_to_public')->default(false)->after('status');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skill_tool');
        Schema::table('skills', function (Blueprint $table) {
            if (Schema::hasColumn('skills', 'lend_tools_to_public')) {
                $table->dropColumn('lend_tools_to_public');
            }
        });
    }
};
