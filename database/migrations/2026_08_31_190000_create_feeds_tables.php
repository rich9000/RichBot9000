<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('feeds')) {
            Schema::create('feeds', function (Blueprint $table) {
                $table->id();
                $table->string('slug', 64)->unique();
                $table->string('name');
                $table->text('description')->nullable();
                $table->string('audience', 32)->default('all');
                $table->unsignedTinyInteger('landing_limit')->default(5);
                $table->boolean('show_on_home')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('feed_posts')) {
            Schema::create('feed_posts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('feed_id')->constrained('feeds')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('title');
                $table->text('body')->nullable();
                $table->boolean('pinned')->default(false);
                $table->timestamp('pinned_at')->nullable();
                $table->timestamp('published_at')->nullable();
                $table->timestamps();

                $table->index(['feed_id', 'pinned', 'published_at']);
            });
        }

        if (! DB::table('feeds')->where('slug', 'updates')->exists()) {
            DB::table('feeds')->insert([
                'slug' => 'updates',
                'name' => 'Updates',
                'description' => 'Admin notices and product updates.',
                'audience' => 'all',
                'landing_limit' => 5,
                'show_on_home' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('feed_posts');
        Schema::dropIfExists('feeds');
    }
};
