<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('token_balances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->unsignedBigInteger('monthly_allotment')->nullable();
            $table->date('period_start');
            $table->unsignedBigInteger('monthly_used')->default(0);
            $table->bigInteger('rollover_balance')->default(0);
            $table->boolean('unlimited')->default(false);
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('token_ledger', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->bigInteger('tokens');
            $table->string('type', 32);
            $table->string('pack_id', 32)->nullable();
            $table->string('stripe_payment_id', 64)->nullable();
            $table->unsignedBigInteger('usage_event_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('usage_event_id')->references('id')->on('usage_events')->nullOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->unique('stripe_payment_id');
            $table->index(['user_id', 'created_at']);
            $table->index(['user_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('token_ledger');
        Schema::dropIfExists('token_balances');
    }
};
