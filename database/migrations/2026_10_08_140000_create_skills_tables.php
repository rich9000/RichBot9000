<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->string('summary')->nullable();
            $table->longText('body');
            $table->string('status')->default('active');
            $table->timestamps();
            $table->unique(['user_id', 'slug']);
        });

        Schema::create('skill_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('skill_group_skill', function (Blueprint $table) {
            $table->id();
            $table->foreignId('skill_group_id')->constrained('skill_groups')->cascadeOnDelete();
            $table->foreignId('skill_id')->constrained('skills')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['skill_group_id', 'skill_id']);
        });

        Schema::create('assistant_skill', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assistant_id')->constrained('assistants')->cascadeOnDelete();
            $table->foreignId('skill_id')->constrained('skills')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['assistant_id', 'skill_id']);
        });

        Schema::create('assistant_skill_group', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assistant_id')->constrained('assistants')->cascadeOnDelete();
            $table->foreignId('skill_group_id')->constrained('skill_groups')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['assistant_id', 'skill_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_skill_group');
        Schema::dropIfExists('assistant_skill');
        Schema::dropIfExists('skill_group_skill');
        Schema::dropIfExists('skill_groups');
        Schema::dropIfExists('skills');
    }
};
