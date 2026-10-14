<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tools', function (Blueprint $table) {
            $table->string('source')->default('native')->after('name');
            $table->string('executor_class')->nullable()->after('source');
            $table->string('executor_method')->nullable()->after('executor_class');
            $table->unsignedBigInteger('mcp_connection_id')->nullable()->after('executor_method');
            $table->string('remote_name')->nullable()->after('mcp_connection_id');
        });
    }

    public function down(): void
    {
        Schema::table('tools', function (Blueprint $table) {
            $table->dropColumn(['source', 'executor_class', 'executor_method', 'mcp_connection_id', 'remote_name']);
        });
    }
};
