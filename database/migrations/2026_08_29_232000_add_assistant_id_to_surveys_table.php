<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surveys', function (Blueprint $table) {
            $table->foreignId('assistant_id')
                ->nullable()
                ->after('status')
                ->constrained('assistants')
                ->nullOnDelete();
        });

        $defaultId = DB::table('assistants')
            ->where('name', 'RichBot 9000 Survey Assistant')
            ->value('id');

        if ($defaultId) {
            DB::table('surveys')->whereNull('assistant_id')->update(['assistant_id' => $defaultId]);
        }
    }

    public function down(): void
    {
        Schema::table('surveys', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assistant_id');
        });
    }
};
