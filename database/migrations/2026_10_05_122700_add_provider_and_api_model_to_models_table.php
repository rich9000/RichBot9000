<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('models', function (Blueprint $table) {
            if (! Schema::hasColumn('models', 'provider')) {
                $table->string('provider', 32)->nullable()->after('name');
            }
            if (! Schema::hasColumn('models', 'api_model')) {
                $table->string('api_model', 128)->nullable()->after('provider');
            }
        });

        $exists = DB::table('models')
            ->where('provider', 'cortana')
            ->where('api_model', 'gpt-oss-20b')
            ->exists();

        if (! $exists) {
            DB::table('models')->insert([
                'type' => 'chat',
                'name' => 'Cortana gpt-oss-20b',
                'provider' => 'cortana',
                'api_model' => 'gpt-oss-20b',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('models')
            ->where('provider', 'cortana')
            ->where('api_model', 'gpt-oss-20b')
            ->delete();

        Schema::table('models', function (Blueprint $table) {
            if (Schema::hasColumn('models', 'api_model')) {
                $table->dropColumn('api_model');
            }
            if (Schema::hasColumn('models', 'provider')) {
                $table->dropColumn('provider');
            }
        });
    }
};
