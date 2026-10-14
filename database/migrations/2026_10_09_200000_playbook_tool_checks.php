<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_playbooks', function (Blueprint $table) {
            if (! Schema::hasColumn('ai_playbooks', 'enforce_tools')) {
                $table->boolean('enforce_tools')->default(false)->after('publish_as_skill');
            }
            if (! Schema::hasColumn('ai_playbooks', 'grant_tools')) {
                $table->boolean('grant_tools')->default(false)->after('enforce_tools');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ai_playbooks', function (Blueprint $table) {
            if (Schema::hasColumn('ai_playbooks', 'grant_tools')) {
                $table->dropColumn('grant_tools');
            }
            if (Schema::hasColumn('ai_playbooks', 'enforce_tools')) {
                $table->dropColumn('enforce_tools');
            }
        });
    }
};
