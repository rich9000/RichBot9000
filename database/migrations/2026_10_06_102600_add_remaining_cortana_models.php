<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $rows = [
            ['type' => 'transcription', 'name' => 'Cortana whisper-1', 'api_model' => 'whisper-1'],
            ['type' => 'chat', 'name' => 'Cortana gpt-oss-20b-search', 'api_model' => 'gpt-oss-20b-search'],
            ['type' => 'chat', 'name' => 'Cortana gemma-3-4b-vision', 'api_model' => 'gemma-3-4b-vision'],
            ['type' => 'chat', 'name' => 'Cortana', 'api_model' => 'cortana'],
        ];

        foreach ($rows as $row) {
            $exists = DB::table('models')
                ->where('provider', 'cortana')
                ->where('api_model', $row['api_model'])
                ->exists();
            if ($exists) {
                continue;
            }
            DB::table('models')->insert([
                'type' => $row['type'],
                'name' => $row['name'],
                'provider' => 'cortana',
                'api_model' => $row['api_model'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('models')
            ->where('provider', 'cortana')
            ->whereIn('api_model', ['whisper-1', 'gpt-oss-20b-search', 'gemma-3-4b-vision', 'cortana'])
            ->delete();
    }
};
