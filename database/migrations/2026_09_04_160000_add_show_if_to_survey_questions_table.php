<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('survey_questions', function (Blueprint $table) {
            $table->unsignedBigInteger('show_if_question_id')->nullable()->after('order');
            $table->string('show_if_answer')->nullable()->after('show_if_question_id');
            $table->foreign('show_if_question_id')
                ->references('id')
                ->on('survey_questions')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('survey_questions', function (Blueprint $table) {
            $table->dropForeign(['show_if_question_id']);
            $table->dropColumn(['show_if_question_id', 'show_if_answer']);
        });
    }
};
