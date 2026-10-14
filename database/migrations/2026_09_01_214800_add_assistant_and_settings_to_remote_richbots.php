<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('remote_richbots', function (Blueprint $table) {
            if (! Schema::hasColumn('remote_richbots', 'assistant_id')) {
                $table->unsignedBigInteger('assistant_id')->nullable()->after('user_id');
            }
            if (! Schema::hasColumn('remote_richbots', 'settings')) {
                $table->json('settings')->nullable()->after('status');
            }
        });

        Schema::table('media_triggers', function (Blueprint $table) {
            if (! Schema::hasColumn('media_triggers', 'details')) {
                $table->string('details')->nullable()->after('action');
            }
        });
    }

    public function down(): void
    {
        Schema::table('remote_richbots', function (Blueprint $table) {
            if (Schema::hasColumn('remote_richbots', 'assistant_id')) {
                $table->dropColumn('assistant_id');
            }
            if (Schema::hasColumn('remote_richbots', 'settings')) {
                $table->dropColumn('settings');
            }
        });

        Schema::table('media_triggers', function (Blueprint $table) {
            if (Schema::hasColumn('media_triggers', 'details')) {
                $table->dropColumn('details');
            }
        });
    }
};
