<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_playbooks', function (Blueprint $table) {
            if (! Schema::hasColumn('ai_playbooks', 'publish_as_skill')) {
                $table->boolean('publish_as_skill')->default(false)->after('is_active');
            }
            if (! Schema::hasColumn('ai_playbooks', 'skill_id')) {
                $table->foreignId('skill_id')->nullable()->after('publish_as_skill')->constrained('skills')->nullOnDelete();
            }
        });
        foreach (['surveys', 'survey_campaigns'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (! Schema::hasColumn($tableName, 'take_playbook_id')) {
                    $table->foreignId('take_playbook_id')->nullable()->constrained('ai_playbooks')->nullOnDelete();
                }
                if (! Schema::hasColumn($tableName, 'completion_playbook_id')) {
                    $table->foreignId('completion_playbook_id')->nullable()->constrained('ai_playbooks')->nullOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['surveys', 'survey_campaigns'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (Schema::hasColumn($tableName, 'completion_playbook_id')) {
                    $table->dropConstrainedForeignId('completion_playbook_id');
                }
                if (Schema::hasColumn($tableName, 'take_playbook_id')) {
                    $table->dropConstrainedForeignId('take_playbook_id');
                }
            });
        }
        Schema::table('ai_playbooks', function (Blueprint $table) {
            if (Schema::hasColumn('ai_playbooks', 'skill_id')) {
                $table->dropConstrainedForeignId('skill_id');
            }
            if (Schema::hasColumn('ai_playbooks', 'publish_as_skill')) {
                $table->dropColumn('publish_as_skill');
            }
        });
    }
};
