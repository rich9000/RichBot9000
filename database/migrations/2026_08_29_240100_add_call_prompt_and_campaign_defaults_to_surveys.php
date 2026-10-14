<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surveys', function (Blueprint $table) {
            $table->text('call_prompt')->nullable()->after('assistant_id');
            $table->foreignId('completion_assistant_id')->nullable()->after('take_prompt')->constrained('assistants')->nullOnDelete();
            $table->text('completion_prompt')->nullable()->after('completion_assistant_id');
        });
    }

    public function down(): void
    {
        Schema::table('surveys', function (Blueprint $table) {
            $table->dropConstrainedForeignId('completion_assistant_id');
            $table->dropColumn(['call_prompt', 'completion_prompt']);
        });
    }
};
