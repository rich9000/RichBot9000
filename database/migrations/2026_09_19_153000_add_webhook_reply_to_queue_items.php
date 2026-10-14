<?php

use App\Models\Parameter;
use App\Models\Tool;
use App\Models\ToolGroup;
use App\Services\Executors\QueueBuilderExecutor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queue_items', function (Blueprint $table) {
            $table->json('verdict')->nullable()->after('payload');
            $table->string('callback_status')->nullable()->after('verdict');
            $table->text('callback_error')->nullable()->after('callback_status');
        });

        $tool = Tool::query()->firstOrNew(['name' => 'webhook_respond']);
        $tool->fill([
            'description' => 'Record a webhook queue verdict (allow, categories, severity, reason). The system sends it to the caller; do not pass a URL.',
            'strict' => true,
            'source' => 'native',
            'executor_class' => QueueBuilderExecutor::class,
            'executor_method' => 'webhook_respond',
            'requires_approval' => false,
            'method' => 'post',
        ]);
        $tool->save();

        Parameter::query()->updateOrCreate(
            ['tool_id' => $tool->id, 'name' => 'allow'],
            ['type' => 'boolean', 'required' => true, 'description' => 'True if the content may be published']
        );
        Parameter::query()->updateOrCreate(
            ['tool_id' => $tool->id, 'name' => 'categories'],
            ['type' => 'array', 'required' => true, 'description' => 'Matched categories such as profanity, bullying, misinformation. Empty if clean.']
        );
        Parameter::query()->updateOrCreate(
            ['tool_id' => $tool->id, 'name' => 'severity'],
            ['type' => 'string', 'required' => true, 'description' => 'none, low, medium, or high']
        );
        Parameter::query()->updateOrCreate(
            ['tool_id' => $tool->id, 'name' => 'reason'],
            ['type' => 'string', 'required' => true, 'description' => 'Short explanation of the verdict']
        );

        $group = ToolGroup::query()->where('name', 'My Queue')->first()
            ?: ToolGroup::query()->where('name', 'like', '%Queue%')->first();
        if ($group && ! $group->tools()->where('tools.id', $tool->id)->exists()) {
            $group->tools()->attach($tool->id);
        }
    }

    public function down(): void
    {
        $tool = Tool::query()->where('name', 'webhook_respond')->first();
        if ($tool) {
            $tool->parameters()->delete();
            $tool->groups()->detach();
            $tool->assistants()->detach();
            $tool->delete();
        }

        Schema::table('queue_items', function (Blueprint $table) {
            $table->dropColumn(['verdict', 'callback_status', 'callback_error']);
        });
    }
};
