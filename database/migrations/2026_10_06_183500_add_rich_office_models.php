<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $rows = [
            ['type' => 'chat', 'name' => 'Rich Office qwen3.5 9B', 'api_model' => 'qwen3.5:9b'],
            ['type' => 'chat', 'name' => 'Rich Office gemma4 12B', 'api_model' => 'gemma4:12b'],
            ['type' => 'chat', 'name' => 'Rich Office gpt-oss 20B', 'api_model' => 'gpt-oss:20b'],
            ['type' => 'transcription', 'name' => 'Rich Office whisper', 'api_model' => 'whisper-1'],
        ];

        foreach ($rows as $row) {
            $exists = DB::table('models')
                ->where('provider', 'rich_office')
                ->where('api_model', $row['api_model'])
                ->exists();
            if ($exists) {
                continue;
            }
            DB::table('models')->insert([
                'type' => $row['type'],
                'name' => $row['name'],
                'provider' => 'rich_office',
                'api_model' => $row['api_model'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('models')
            ->where('provider', 'rich_office')
            ->whereIn('api_model', ['qwen3.5:9b', 'gemma4:12b', 'gpt-oss:20b', 'whisper-1'])
            ->delete();
    }
};
