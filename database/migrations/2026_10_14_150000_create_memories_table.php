<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('memories')) {
            return;
        }
        Schema::create('memories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // 0 = account-wide memory, otherwise the assistant that owns it.
            $table->unsignedBigInteger('assistant_id')->default(0);
            $table->string('name', 191);
            $table->text('value');
            $table->unsignedBigInteger('saved_by_assistant_id')->nullable();
            $table->uuid('conversation_id')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'assistant_id', 'name']);
            $table->index(['user_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memories');
    }
};
