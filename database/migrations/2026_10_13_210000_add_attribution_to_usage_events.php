<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->foreignId('assistant_id')->nullable()->after('conversation_id')->constrained('assistants')->nullOnDelete();
            $table->string('subject_type', 32)->nullable()->after('assistant_id');
            $table->string('subject_id', 64)->nullable()->after('subject_type');
            $table->index(['assistant_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
            $table->index('created_at');
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->dropIndex(['assistant_id', 'created_at']);
            $table->dropIndex(['subject_type', 'subject_id']);
            $table->dropIndex(['created_at']);
            $table->dropConstrainedForeignId('assistant_id');
            $table->dropColumn(['subject_type', 'subject_id']);
        });
    }

    private function backfill(): void
    {
        DB::table('usage_events')
            ->whereNotNull('conversation_id')
            ->orderBy('id')
            ->chunkById(400, function ($rows) {
                $conversationIds = $rows->pluck('conversation_id')->filter()->unique()->values();
                if ($conversationIds->isEmpty()) {
                    return;
                }

                $conversations = DB::table('conversations')
                    ->whereIn('id', $conversationIds)
                    ->get(['id', 'assistant_id', 'path_state'])
                    ->keyBy('id');

                $jobs = DB::table('ai_jobs')
                    ->whereIn('conversation_id', $conversationIds)
                    ->orderBy('id')
                    ->get(['conversation_id', 'ai_playbook_id', 'fired_by']);
                $jobByConversation = [];
                foreach ($jobs as $job) {
                    $jobByConversation[$job->conversation_id] = $job;
                }

                $assistantIds = $conversations->pluck('assistant_id')->filter()->map(fn ($id) => (int) $id)->unique()->values();
                $validAssistants = $assistantIds->isEmpty()
                    ? []
                    : DB::table('assistants')->whereIn('id', $assistantIds)->pluck('id')->map(fn ($id) => (int) $id)->all();
                $validAssistants = array_fill_keys($validAssistants, true);

                foreach ($rows as $row) {
                    $conversation = $conversations->get($row->conversation_id);
                    if (! $conversation) {
                        continue;
                    }
                    $changes = [];
                    $assistantId = $conversation->assistant_id ? (int) $conversation->assistant_id : null;
                    if ($row->assistant_id === null && $assistantId && isset($validAssistants[$assistantId])) {
                        $changes['assistant_id'] = $assistantId;
                    }
                    if ($row->subject_type === null) {
                        [$type, $id] = $this->subjectFor($conversation, $jobByConversation[$row->conversation_id] ?? null);
                        if ($type && $id) {
                            $changes['subject_type'] = $type;
                            $changes['subject_id'] = $id;
                        }
                    }
                    if ($changes) {
                        DB::table('usage_events')->where('id', $row->id)->update($changes);
                    }
                }
            });
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function subjectFor(object $conversation, ?object $job): array
    {
        $state = json_decode((string) ($conversation->path_state ?? ''), true);
        if (! is_array($state)) {
            $state = [];
        }
        if (! empty($state['cronbot_id'])) {
            return ['cronbot', (string) $state['cronbot_id']];
        }
        if (! empty($state['queue_id'])) {
            return ['queue', (string) $state['queue_id']];
        }

        $fired = [];
        if ($job && $job->fired_by) {
            $decoded = json_decode((string) $job->fired_by, true);
            $fired = is_array($decoded) ? $decoded : [];
        }
        $kind = (string) ($fired['kind'] ?? '');
        if ($kind === 'cronbot' && ! empty($fired['id'])) {
            return ['cronbot', (string) $fired['id']];
        }
        if ($kind === 'queue' && ! empty($fired['queue_id'])) {
            return ['queue', (string) $fired['queue_id']];
        }
        if ($job && $job->ai_playbook_id) {
            return ['playbook', (string) $job->ai_playbook_id];
        }

        return [null, null];
    }
};
