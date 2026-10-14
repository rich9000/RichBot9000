<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meetings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->timestamp('starts_at');
            $table->unsignedInteger('duration_minutes')->default(60);
            $table->string('status')->default('scheduled');
            $table->foreignId('presenter_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('current_agenda_item_id')->nullable();
            $table->unsignedBigInteger('current_slide_id')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('takeaway_assistant_id')->nullable()->constrained('assistants')->nullOnDelete();
            $table->string('takeaway_preset')->default('standup');
            $table->text('takeaway_prompt')->nullable();
            $table->timestamp('takeaway_run_at')->nullable();
            $table->uuid('takeaway_conversation_id')->nullable();
            $table->text('takeaway_error')->nullable();
            $table->text('minutes')->nullable();
            $table->foreignId('after_assistant_id')->nullable()->constrained('assistants')->nullOnDelete();
            $table->text('after_prompt')->nullable();
            $table->timestamp('after_run_at')->nullable();
            $table->uuid('after_conversation_id')->nullable();
            $table->text('after_error')->nullable();
            $table->longText('report_body')->nullable();
            $table->timestamp('report_sent_at')->nullable();
            $table->timestamps();
        });

        Schema::create('meeting_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('role')->default('attendee');
            $table->string('invite_token', 64)->unique();
            $table->string('rsvp')->default('pending');
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('meeting_agenda_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('notes')->nullable();
            $table->unsignedInteger('order')->default(0);
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('meeting_slides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_agenda_item_id')->constrained('meeting_agenda_items')->cascadeOnDelete();
            $table->unsignedInteger('order')->default(0);
            $table->string('kind')->default('markdown');
            $table->string('title')->nullable();
            $table->longText('body')->nullable();
            $table->string('image_path')->nullable();
            $table->timestamps();
        });

        Schema::create('meeting_recordings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('meeting_member_id')->nullable()->constrained('meeting_members')->nullOnDelete();
            $table->string('kind')->default('presenter_audio');
            $table->string('status')->default('pending');
            $table->string('file_path')->nullable();
            $table->unsignedInteger('duration')->nullable();
            $table->longText('transcription')->nullable();
            $table->longText('live_transcript')->nullable();
            $table->foreignId('audio_file_id')->nullable()->constrained('audio_files')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamps();
        });

        Schema::create('meeting_recording_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_recording_id')->constrained('meeting_recordings')->cascadeOnDelete();
            $table->unsignedInteger('seq');
            $table->string('path');
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('byte_size')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('captioned_at')->nullable();
            $table->timestamps();
            $table->unique(['meeting_recording_id', 'seq']);
        });

        Schema::create('meeting_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $table->string('type')->default('cursor');
            $table->unsignedBigInteger('agenda_item_id')->nullable();
            $table->unsignedBigInteger('slide_id')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('at');
            $table->timestamps();
        });

        Schema::create('meeting_action_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('details')->nullable();
            $table->foreignId('assignee_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assignee_member_id')->nullable()->constrained('meeting_members')->nullOnDelete();
            $table->string('assignee_name')->nullable();
            $table->string('assignee_email')->nullable();
            $table->date('due_on')->nullable();
            $table->string('status')->default('open');
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_action_items');
        Schema::dropIfExists('meeting_events');
        Schema::dropIfExists('meeting_recording_chunks');
        Schema::dropIfExists('meeting_recordings');
        Schema::dropIfExists('meeting_slides');
        Schema::dropIfExists('meeting_agenda_items');
        Schema::dropIfExists('meeting_members');
        Schema::dropIfExists('meetings');
    }
};
