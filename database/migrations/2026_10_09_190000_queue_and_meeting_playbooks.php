<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queues', function (Blueprint $table) {
            if (! Schema::hasColumn('queues', 'playbook_id')) {
                $table->foreignId('playbook_id')->nullable()->after('steps')->constrained('ai_playbooks')->nullOnDelete();
            }
            if (! Schema::hasColumn('queues', 'playbook_assistant_id')) {
                $table->foreignId('playbook_assistant_id')->nullable()->after('playbook_id')->constrained('assistants')->nullOnDelete();
            }
        });
        Schema::table('meetings', function (Blueprint $table) {
            if (! Schema::hasColumn('meetings', 'after_playbook_id')) {
                $table->foreignId('after_playbook_id')->nullable()->after('after_prompt')->constrained('ai_playbooks')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            if (Schema::hasColumn('meetings', 'after_playbook_id')) {
                $table->dropConstrainedForeignId('after_playbook_id');
            }
        });
        Schema::table('queues', function (Blueprint $table) {
            if (Schema::hasColumn('queues', 'playbook_assistant_id')) {
                $table->dropConstrainedForeignId('playbook_assistant_id');
            }
            if (Schema::hasColumn('queues', 'playbook_id')) {
                $table->dropConstrainedForeignId('playbook_id');
            }
        });
    }
};
