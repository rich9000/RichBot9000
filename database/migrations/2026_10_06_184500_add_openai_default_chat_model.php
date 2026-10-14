<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('models')
            ->where('provider', 'openai')
            ->where('api_model', 'gpt-4o-mini')
            ->exists();
        if ($exists) {
            return;
        }

        DB::table('models')->insert([
            'type' => 'chat',
            'name' => 'OpenAI gpt-4o-mini',
            'provider' => 'openai',
            'api_model' => 'gpt-4o-mini',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('models')
            ->where('provider', 'openai')
            ->where('api_model', 'gpt-4o-mini')
            ->delete();
    }
};
