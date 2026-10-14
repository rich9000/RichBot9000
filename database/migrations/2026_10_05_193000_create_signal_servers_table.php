<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signal_servers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('audience', 32)->default('admin');
            $table->string('group_name');
            $table->string('group_id');
            $table->string('listener', 32)->default('easy_mode');
            $table->string('easy_mode_page')->nullable();
            $table->foreignId('assistant_id')->nullable()->constrained('assistants')->nullOnDelete();
            $table->foreignId('conversation_path_id')->nullable()->constrained('conversation_paths')->nullOnDelete();
            $table->string('sender_name')->default('Easy mode');
            $table->string('status', 16)->default('active');
            $table->timestamps();

            $table->unique('group_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signal_servers');
    }
};
