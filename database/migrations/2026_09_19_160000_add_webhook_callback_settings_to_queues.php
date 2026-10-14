<?php

use App\Models\Queue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queues', function (Blueprint $table) {
            $table->string('callback_source', 32)->default(Queue::CALLBACK_REQUEST)->after('webhook_token');
            $table->text('callback_url')->nullable()->after('callback_source');
            $table->string('callback_token', 64)->nullable()->unique()->after('callback_url');
        });

        $ids = DB::table('queues')
            ->where('type', Queue::TYPE_WEBHOOK)
            ->whereNull('callback_token')
            ->pluck('id');
        foreach ($ids as $id) {
            DB::table('queues')->where('id', $id)->update([
                'callback_token' => Str::random(48),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('queues', function (Blueprint $table) {
            $table->dropUnique(['callback_token']);
            $table->dropColumn(['callback_source', 'callback_url', 'callback_token']);
        });
    }
};
