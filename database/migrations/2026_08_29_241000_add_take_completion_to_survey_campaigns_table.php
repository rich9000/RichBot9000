<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('survey_campaigns', function (Blueprint $table) {
            $table->foreignId('take_assistant_id')->nullable()->after('kind')->constrained('assistants')->nullOnDelete();
            $table->text('take_prompt')->nullable()->after('take_assistant_id');
        });
    }

    public function down(): void
    {
        Schema::table('survey_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('take_assistant_id');
            $table->dropColumn('take_prompt');
        });
    }
};
