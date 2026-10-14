<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('queues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type')->default('richbot9000_email');
            $table->string('email');
            $table->text('password');
            $table->json('steps');
            $table->boolean('is_active')->default(false);
            $table->timestamp('last_run_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('queue_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('queue_id')->constrained('queues')->cascadeOnDelete();
            $table->string('external_id');
            $table->string('from_address')->nullable();
            $table->string('subject')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->string('status')->default('processed');
            $table->uuid('conversation_id')->nullable();
            $table->longText('result_text')->nullable();
            $table->json('step_results')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(['queue_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_items');
        Schema::dropIfExists('queues');
    }
};
