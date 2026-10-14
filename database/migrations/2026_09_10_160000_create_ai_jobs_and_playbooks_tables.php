<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_playbooks', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->json('match_hints')->nullable();
            $table->json('slot_schema')->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ai_playbook_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_playbook_id')->constrained('ai_playbooks')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->string('label');
            $table->foreignId('assistant_id')->nullable()->constrained('assistants')->nullOnDelete();
            $table->text('brief')->nullable();
            $table->json('suggested_tools')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('conversation_id');
            $table->foreignId('ai_playbook_id')->nullable()->constrained('ai_playbooks')->nullOnDelete();
            $table->text('goal');
            $table->json('facts')->nullable();
            $table->string('status', 32)->default('planning');
            $table->unsignedBigInteger('current_step_id')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();

            $table->foreign('conversation_id')->references('id')->on('conversations')->cascadeOnDelete();
            $table->index(['conversation_id', 'status']);
        });

        Schema::create('ai_job_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_job_id')->constrained('ai_jobs')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->string('label');
            $table->foreignId('assistant_id')->nullable()->constrained('assistants')->nullOnDelete();
            $table->text('brief')->nullable();
            $table->string('status', 32)->default('pending');
            $table->json('result')->nullable();
            $table->unsignedBigInteger('tool_approval_id')->nullable();
            $table->timestamps();

            $table->index(['ai_job_id', 'position']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            if (! Schema::hasColumn('conversations', 'ai_job_id')) {
                $table->unsignedBigInteger('ai_job_id')->nullable()->after('orchestrator_id');
                $table->foreign('ai_job_id')->references('id')->on('ai_jobs')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            if (Schema::hasColumn('conversations', 'ai_job_id')) {
                $table->dropForeign(['ai_job_id']);
                $table->dropColumn('ai_job_id');
            }
        });
        Schema::dropIfExists('ai_job_steps');
        Schema::dropIfExists('ai_jobs');
        Schema::dropIfExists('ai_playbook_steps');
        Schema::dropIfExists('ai_playbooks');
    }
};
