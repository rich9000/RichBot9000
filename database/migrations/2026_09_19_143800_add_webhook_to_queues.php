<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queues', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->text('password')->nullable()->change();
            $table->string('webhook_token', 64)->nullable()->unique()->after('password');
        });

        Schema::table('queue_items', function (Blueprint $table) {
            $table->json('payload')->nullable()->after('error');
        });
    }

    public function down(): void
    {
        Schema::table('queue_items', function (Blueprint $table) {
            $table->dropColumn('payload');
        });

        Schema::table('queues', function (Blueprint $table) {
            $table->dropUnique(['webhook_token']);
            $table->dropColumn('webhook_token');
            $table->string('email')->nullable(false)->change();
            $table->text('password')->nullable(false)->change();
        });
    }
};
