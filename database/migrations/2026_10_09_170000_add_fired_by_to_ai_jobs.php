<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_jobs', function (Blueprint $table) {
            if (! Schema::hasColumn('ai_jobs', 'fired_by')) {
                $table->json('fired_by')->nullable()->after('facts');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ai_jobs', function (Blueprint $table) {
            if (Schema::hasColumn('ai_jobs', 'fired_by')) {
                $table->dropColumn('fired_by');
            }
        });
    }
};
