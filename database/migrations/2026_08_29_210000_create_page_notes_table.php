<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('page_notes')) {
            return;
        }

        Schema::create('page_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 32);
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('page_path', 500)->nullable();
            $table->string('page_url', 1000)->nullable();
            $table->string('status', 32)->default('open');
            $table->timestamps();

            $table->index(['status', 'type']);
            $table->index('page_path');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_notes');
    }
};
