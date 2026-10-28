<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Headless RichBot devices enroll themselves, log in with their own secret,
 * and wait with a pairing code until someone claims them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('remote_richbots', function (Blueprint $table) {
            if (! Schema::hasColumn('remote_richbots', 'device_secret_hash')) {
                $table->string('device_secret_hash', 64)->nullable()->after('remote_richbot_id');
            }
            if (! Schema::hasColumn('remote_richbots', 'pairing_code')) {
                $table->string('pairing_code', 16)->nullable()->unique()->after('device_secret_hash');
            }
            if (! Schema::hasColumn('remote_richbots', 'claimed_at')) {
                $table->timestamp('claimed_at')->nullable()->after('last_seen');
            }
            if (! Schema::hasColumn('remote_richbots', 'client_info')) {
                $table->json('client_info')->nullable()->after('settings');
            }
        });
    }

    public function down(): void
    {
        Schema::table('remote_richbots', function (Blueprint $table) {
            foreach (['device_secret_hash', 'pairing_code', 'claimed_at', 'client_info'] as $column) {
                if (Schema::hasColumn('remote_richbots', $column)) {
                    if ($column === 'pairing_code') {
                        $table->dropUnique(['pairing_code']);
                    }
                    $table->dropColumn($column);
                }
            }
        });
    }
};
