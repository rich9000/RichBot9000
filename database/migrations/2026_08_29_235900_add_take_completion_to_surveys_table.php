<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surveys', function (Blueprint $table) {
            $table->foreignId('take_assistant_id')->nullable()->after('assistant_id')->constrained('assistants')->nullOnDelete();
            $table->text('take_prompt')->nullable()->after('take_assistant_id');
        });

        Schema::table('survey_responses', function (Blueprint $table) {
            $table->timestamp('take_run_at')->nullable()->after('completed_at');
            $table->string('take_conversation_id')->nullable()->after('take_run_at');
            $table->text('take_error')->nullable()->after('take_conversation_id');
        });
    }

    public function down(): void
    {
        Schema::table('survey_responses', function (Blueprint $table) {
            $table->dropColumn(['take_run_at', 'take_conversation_id', 'take_error']);
        });
        Schema::table('surveys', function (Blueprint $table) {
            $table->dropConstrainedForeignId('take_assistant_id');
            $table->dropColumn('take_prompt');
        });
    }
};
