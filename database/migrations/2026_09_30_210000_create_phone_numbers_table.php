<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phone_numbers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('access', 16)->default('private');
            $table->string('provider', 32);
            $table->string('name');
            $table->string('number', 64);
            $table->string('e164', 20)->nullable();
            $table->string('direction', 16)->default('both');
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('description')->nullable();
            $table->text('secret')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();

            $table->index(['access', 'is_active']);
            $table->index(['user_id', 'access']);
            $table->unique(['provider', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_numbers');
    }
};
