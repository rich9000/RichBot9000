<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_playbook_steps', function (Blueprint $table) {
            $table->string('kind', 16)->default('do')->after('position');
            $table->unsignedInteger('wave')->default(0)->after('kind');
            $table->string('on_fail', 16)->default('stop')->after('suggested_tools');
        });
        Schema::table('ai_job_steps', function (Blueprint $table) {
            $table->string('kind', 16)->default('do')->after('position');
            $table->unsignedInteger('wave')->default(0)->after('kind');
            $table->string('on_fail', 16)->default('stop')->after('brief');
        });
        \Illuminate\Support\Facades\DB::statement('update ai_playbook_steps set wave = position');
        \Illuminate\Support\Facades\DB::statement('update ai_job_steps set wave = position');
    }

    public function down(): void
    {
        Schema::table('ai_playbook_steps', function (Blueprint $table) {
            $table->dropColumn(['kind', 'wave', 'on_fail']);
        });
        Schema::table('ai_job_steps', function (Blueprint $table) {
            $table->dropColumn(['kind', 'wave', 'on_fail']);
        });
    }
};
