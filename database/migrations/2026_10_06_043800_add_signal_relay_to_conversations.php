<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('conversations', 'signal_relay')) {
            return;
        }

        Schema::table('conversations', function (Blueprint $table) {
            $table->boolean('signal_relay')->default(false)->after('room');
            $table->index('signal_relay');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('conversations', 'signal_relay')) {
            return;
        }

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['signal_relay']);
            $table->dropColumn('signal_relay');
        });
    }
};
