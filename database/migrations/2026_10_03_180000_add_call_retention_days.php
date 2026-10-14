<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistants', function (Blueprint $table) {
            $table->unsignedSmallInteger('call_retention_days')->nullable()->after('is_public');
        });
        Schema::table('conversation_paths', function (Blueprint $table) {
            $table->unsignedSmallInteger('call_retention_days')->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('assistants', function (Blueprint $table) {
            $table->dropColumn('call_retention_days');
        });
        Schema::table('conversation_paths', function (Blueprint $table) {
            $table->dropColumn('call_retention_days');
        });
    }
};
