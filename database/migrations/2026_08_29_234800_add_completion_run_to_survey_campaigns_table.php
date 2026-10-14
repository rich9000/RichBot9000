<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('survey_campaigns', function (Blueprint $table) {
            $table->foreignId('completion_assistant_id')->nullable()->after('kind')->constrained('assistants')->nullOnDelete();
            $table->text('completion_prompt')->nullable()->after('completion_assistant_id');
            $table->timestamp('completion_run_at')->nullable()->after('completion_prompt');
            $table->string('completion_conversation_id')->nullable()->after('completion_run_at');
            $table->text('completion_error')->nullable()->after('completion_conversation_id');
        });
    }

    public function down(): void
    {
        Schema::table('survey_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('completion_assistant_id');
            $table->dropColumn([
                'completion_prompt',
                'completion_run_at',
                'completion_conversation_id',
                'completion_error',
            ]);
        });
    }
};
