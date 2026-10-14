<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('survey_campaigns', function (Blueprint $table) {
            $table->string('invite_channel', 16)->nullable()->after('kind');
        });
        Schema::table('survey_contacts', function (Blueprint $table) {
            $table->string('invite_channel', 16)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('survey_campaigns', function (Blueprint $table) {
            $table->dropColumn('invite_channel');
        });
        Schema::table('survey_contacts', function (Blueprint $table) {
            $table->dropColumn('invite_channel');
        });
    }
};
