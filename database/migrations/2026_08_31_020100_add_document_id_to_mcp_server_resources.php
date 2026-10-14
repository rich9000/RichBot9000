<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mcp_server_resources', 'document_id')) {
            Schema::table('mcp_server_resources', function (Blueprint $table) {
                $table->foreignId('document_id')->nullable()->after('media_id')->constrained('documents')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mcp_server_resources', 'document_id')) {
            Schema::table('mcp_server_resources', function (Blueprint $table) {
                $table->dropConstrainedForeignId('document_id');
            });
        }
    }
};
