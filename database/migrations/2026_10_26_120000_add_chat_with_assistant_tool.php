<?php

use App\Models\Tool;
use App\Services\Executors\AssistantChatExecutor;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        if (Tool::query()->where('executor_method', 'chat_with_assistant')->exists()) {
            return;
        }

        $tool = Tool::query()->create([
            'name' => 'chat_with_assistant',
            'source' => 'native',
            'executor_class' => AssistantChatExecutor::class,
            'executor_method' => 'chat_with_assistant',
            'description' => 'Send a message to a RichBot assistant and get its reply. '
                .'Returns conversation_id; pass it back to continue the same conversation. '
                .'Over MCP, leave assistant out to talk to the assistant this tool was published from.',
            'strict' => false,
            'requires_approval' => false,
        ]);

        foreach ([
            ['message', 'What to say to the assistant', true],
            ['assistant', 'Name or id of the assistant to talk to', false],
            ['conversation_id', 'conversation_id from an earlier reply, to continue that conversation', false],
        ] as [$name, $description, $required]) {
            $tool->parameters()->create([
                'name' => $name,
                'type' => 'string',
                'description' => $description,
                'required' => $required,
            ]);
        }
    }

    public function down(): void
    {
        $tool = Tool::query()->where('executor_method', 'chat_with_assistant')->first();
        if ($tool) {
            $tool->parameters()->delete();
            $tool->delete();
        }
    }
};
