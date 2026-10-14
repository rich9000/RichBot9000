<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orchestrators', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->foreignId('primary_assistant_id')->nullable()->constrained('assistants')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('orchestrator_assistant', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orchestrator_id')->constrained('orchestrators')->cascadeOnDelete();
            $table->foreignId('assistant_id')->constrained('assistants')->cascadeOnDelete();
            $table->string('label')->nullable();
            $table->text('handles')->nullable();
            $table->string('default_path')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['orchestrator_id', 'assistant_id']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            if (! Schema::hasColumn('conversations', 'orchestrator_id')) {
                $table->foreignId('orchestrator_id')->nullable()->after('assistant_id')->constrained('orchestrators')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            if (Schema::hasColumn('conversations', 'orchestrator_id')) {
                $table->dropConstrainedForeignId('orchestrator_id');
            }
        });
        Schema::dropIfExists('orchestrator_assistant');
        Schema::dropIfExists('orchestrators');
    }
};
