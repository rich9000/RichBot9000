<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_triggers', function (Blueprint $table) {
            if (! Schema::hasColumn('media_triggers', 'match_mode')) {
                $table->string('match_mode', 32)->default('contains_word')->after('prompt');
            }
            if (! Schema::hasColumn('media_triggers', 'target_type')) {
                $table->string('target_type', 32)->default('tool')->after('match_mode');
            }
        });
    }

    public function down(): void
    {
        Schema::table('media_triggers', function (Blueprint $table) {
            if (Schema::hasColumn('media_triggers', 'match_mode')) {
                $table->dropColumn('match_mode');
            }
            if (Schema::hasColumn('media_triggers', 'target_type')) {
                $table->dropColumn('target_type');
            }
        });
    }
};
