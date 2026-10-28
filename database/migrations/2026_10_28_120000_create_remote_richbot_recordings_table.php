<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Speech segments a headless RichBot recorded, with their transcripts and (optionally) audio.
     */
    public function up(): void
    {
        Schema::create('remote_richbot_recordings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('remote_richbot_id')->constrained('remote_richbots')->cascadeOnDelete();
            $table->string('segment_id', 64);
            $table->dateTime('started_at', 3);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->text('live_text')->nullable();
            $table->text('text')->nullable();
            $table->string('text_model', 64)->nullable();
            $table->string('audio_path')->nullable();
            $table->unsignedInteger('audio_bytes')->nullable();
            $table->timestamps();

            $table->unique(['remote_richbot_id', 'segment_id']);
            $table->index(['remote_richbot_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('remote_richbot_recordings');
    }
};
