<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\ConversationPath;
use App\Models\EventLog;
use App\Models\PhoneNumber;
use App\Models\PhoneTreeCall;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

class CallRecordPurgeService
{
    /**
     * @param  array<string, mixed>  $filter
     * @return array<string, mixed>
     */
    public function purge(array $filter, bool $dryRun, ?User $actor, string $source): array
    {
        $assistantId = $this->optionalInt($filter['assistant_id'] ?? null);
        $pathId = $this->optionalInt($filter['path_id'] ?? $filter['conversation_path_id'] ?? null);
        if (! $assistantId && ! $pathId) {
            throw new InvalidArgumentException('Pick an assistant or a conversation path. A delete with no filter is refused.');
        }

        $protected = $this->protectedTargets();
        if ($pathId && in_array($pathId, $protected['path_ids'], true)) {
            throw new InvalidArgumentException('That path is a Richbot9000 or Rainbow line (785/866). Its records were not changed.');
        }

        $from = $this->optionalDate($filter['date_from'] ?? null, false);
        $to = $this->optionalDate($filter['date_to'] ?? null, true);
        $query = $this->query($assistantId, $pathId, $from, $to);

        $counts = [
            'conversations' => 0,
            'messages' => 0,
            'phone_calls' => 0,
            'recordings' => 0,
            'transcriptions' => 0,
            'files' => 0,
            'skipped_protected' => 0,
        ];
        $files = [];
        $ids = [];

        foreach ($query->cursor() as $conversation) {
            if ($this->isProtectedConversation($conversation, $protected)) {
                $counts['skipped_protected']++;
                continue;
            }
            $counts['conversations']++;
            $counts['messages'] += $conversation->messages()->count();
            $call = $conversation->phone_tree_call_id
                ? PhoneTreeCall::withTrashed()->with(['recordings', 'transcriptions'])->find($conversation->phone_tree_call_id)
                : null;
            if ($call) {
                $counts['phone_calls']++;
                $counts['recordings'] += $call->recordings->count();
                $counts['transcriptions'] += $call->transcriptions->count();
                foreach ($call->recordings as $recording) {
                    $this->collectLocalFile((string) $recording->recording_url, $files);
                }
            }
            $this->collectConversationFiles($conversation, $files);
            $ids[] = $conversation->id;
        }
        $counts['files'] = count($files);

        $result = [
            'dry_run' => $dryRun,
            'assistant_id' => $assistantId,
            'path_id' => $pathId,
            'date_from' => $from?->toDateString(),
            'date_to' => $to?->toDateString(),
            'counts' => $counts,
        ];
        if ($dryRun) {
            return $result;
        }

        foreach (array_chunk($ids, 50) as $chunk) {
            $rows = Conversation::query()->whereIn('id', $chunk)->get();
            foreach ($rows as $conversation) {
                $this->deleteOne($conversation);
            }
        }
        foreach ($files as $path) {
            $this->deleteStoragePath($path);
        }

        $this->writeLog($actor, $source, $assistantId, $pathId, $result);
        $result['deleted'] = true;

        return $result;
    }

    /**
     * @return array{target: string, id: int, call_retention_days: int|null}
     */
    public function setRetention(?int $assistantId, ?int $pathId, ?int $days): array
    {
        if (($assistantId && $pathId) || (! $assistantId && ! $pathId)) {
            throw new InvalidArgumentException('Set retention on one assistant or one path.');
        }
        if ($days !== null && ($days < 1 || $days > 3650)) {
            throw new InvalidArgumentException('Retention days must be from 1 to 3650, or blank to keep records.');
        }

        $protected = $this->protectedTargets();
        if ($pathId && in_array($pathId, $protected['path_ids'], true)) {
            throw new InvalidArgumentException('That path is a Richbot9000 or Rainbow line (785/866). Retention was not changed.');
        }

        if ($assistantId) {
            $row = Assistant::query()->find($assistantId);
            if (! $row) {
                throw new InvalidArgumentException('Assistant not found.');
            }
            $row->call_retention_days = $days;
            $row->save();

            return ['target' => 'assistant', 'id' => $row->id, 'call_retention_days' => $row->call_retention_days];
        }

        $row = ConversationPath::query()->find($pathId);
        if (! $row) {
            throw new InvalidArgumentException('Conversation path not found.');
        }
        $row->call_retention_days = $days;
        $row->save();

        return ['target' => 'path', 'id' => $row->id, 'call_retention_days' => $row->call_retention_days];
    }

    public function purgeExpired(): array
    {
        $ran = [];
        $protected = $this->protectedTargets();
        $cutoffFor = fn (int $days) => now()->subDays($days)->toDateTimeString();

        foreach (Assistant::query()->whereNotNull('call_retention_days')->where('call_retention_days', '>=', 1)->get() as $assistant) {
            if (in_array((int) $assistant->id, $protected['assistant_ids'], true)) {
                continue;
            }
            $ran[] = $this->purge([
                'assistant_id' => $assistant->id,
                'date_to' => $cutoffFor((int) $assistant->call_retention_days),
            ], false, null, 'schedule');
        }
        foreach (ConversationPath::query()->whereNotNull('call_retention_days')->where('call_retention_days', '>=', 1)->get() as $path) {
            if (in_array((int) $path->id, $protected['path_ids'], true)) {
                continue;
            }
            $ran[] = $this->purge([
                'path_id' => $path->id,
                'date_to' => $cutoffFor((int) $path->call_retention_days),
            ], false, null, 'schedule');
        }

        return $ran;
    }

    /**
     * @return array{path_ids: array<int, int>, assistant_ids: array<int, int>, phones: array<int, string>}
     */
    public function protectedTargets(): array
    {
        $inbound = app(ConversationPathInboundService::class);
        $pathIds = [];
        $phones = ['7853699633', '7853691557', '8665947659'];
        foreach (PhoneNumber::query()->get() as $line) {
            $digits = $inbound->digits($line->e164 ?: $line->number);
            $last10 = $inbound->last10($digits);
            if ($this->isLineNumber($last10)) {
                $phones[] = $last10;
                foreach ($inbound->assignmentsFor($line) as $row) {
                    $pathIds[] = (int) $row['conversation_path_id'];
                }
            }
        }
        foreach (ConversationPath::query()->get() as $path) {
            $nameDigits = $inbound->last10($inbound->digits($path->name));
            $numbers = $inbound->numbersOnPath($path);
            $hit = $this->isLineNumber($nameDigits);
            foreach ($numbers as $number) {
                $last10 = $inbound->last10($inbound->digits($number));
                if ($this->isLineNumber($last10)) {
                    $phones[] = $last10;
                    $hit = true;
                }
            }
            if ($hit) {
                $pathIds[] = (int) $path->id;
            }
        }
        $pathIds = array_values(array_unique($pathIds));
        $assistantIds = [];
        if ($pathIds) {
            foreach (ConversationPath::query()->whereIn('id', $pathIds)->get() as $path) {
                $this->collectAssistantIds($path->nodes, $assistantIds);
            }
        }

        return [
            'path_ids' => $pathIds,
            'assistant_ids' => array_values(array_unique($assistantIds)),
            'phones' => array_values(array_unique($phones)),
        ];
    }

    private function query(?int $assistantId, ?int $pathId, ?Carbon $from, ?Carbon $to): Builder
    {
        $query = Conversation::query()->orderBy('id');
        if ($assistantId) {
            $query->where('assistant_id', $assistantId);
        }
        if ($pathId) {
            $query->where('conversation_path_id', $pathId);
        }
        if ($from) {
            $query->where('created_at', '>=', $from);
        }
        if ($to) {
            $query->where('created_at', '<=', $to);
        }

        return $query;
    }

    /**
     * @param  array{path_ids: array<int, int>, assistant_ids: array<int, int>, phones: array<int, string>}  $protected
     */
    private function isProtectedConversation(Conversation $conversation, array $protected): bool
    {
        if ($conversation->conversation_path_id && in_array((int) $conversation->conversation_path_id, $protected['path_ids'], true)) {
            return true;
        }
        if (! $protected['phones']) {
            return false;
        }
        $found = false;
        $this->walk($conversation->path_state, function ($value) use ($protected, &$found) {
            if ($found || ! is_string($value)) {
                return;
            }
            $digits = preg_replace('/\D+/', '', $value) ?: '';
            $last10 = strlen($digits) > 10 ? substr($digits, -10) : $digits;
            if ($last10 !== '' && in_array($last10, $protected['phones'], true)) {
                $found = true;
            }
        });

        return $found;
    }

    private function deleteOne(Conversation $conversation): void
    {
        if ($conversation->phone_tree_call_id) {
            $call = PhoneTreeCall::withTrashed()->find($conversation->phone_tree_call_id);
            if ($call) {
                $call->recordings()->withTrashed()->forceDelete();
                $call->transcriptions()->withTrashed()->forceDelete();
                $call->forceDelete();
            }
        }
        $conversation->messages()->delete();
        $conversation->delete();
    }

    /**
     * @param  array<int, string>  $files
     */
    private function collectConversationFiles(Conversation $conversation, array &$files): void
    {
        $room = (string) $conversation->room;
        if ($room !== '' && preg_match('/^[A-Za-z0-9_-]+$/', $room)) {
            $log = storage_path('logs/bare_call_'.$room.'.log');
            if (is_file($log)) {
                $files[$log] = $log;
            }
        }
        $this->walk($conversation->path_state, function ($value, $key) use (&$files) {
            if (in_array((string) $key, ['stream_sid', 'streamSid'], true) && is_string($value) && preg_match('/^[A-Za-z0-9]+$/', $value)) {
                $dir = storage_path('app/audio_recordings/'.$value);
                if (is_dir($dir)) {
                    $files[$dir] = $dir;
                }
            }
            if (is_string($value)) {
                $this->collectLocalFile($value, $files);
            }
        });
    }

    /**
     * @param  array<int, string>  $files
     */
    private function collectLocalFile(string $value, array &$files): void
    {
        if ($value === '' || ! str_contains($value, 'audio_recordings')) {
            return;
        }
        $root = storage_path('app/audio_recordings');
        $path = $value;
        if (! str_starts_with($path, '/')) {
            $path = storage_path('app/'.ltrim($path, '/'));
        }
        $real = realpath($path);
        if ($real && str_starts_with($real, $root)) {
            $files[$real] = $real;
        }
    }

    private function deleteStoragePath(string $path): void
    {
        $root = storage_path('app/audio_recordings');
        $logs = storage_path('logs');
        $real = realpath($path);
        if (! $real) {
            return;
        }
        if (str_starts_with($real, $root)) {
            is_dir($real) ? File::deleteDirectory($real) : File::delete($real);

            return;
        }
        if (str_starts_with($real, $logs) && str_contains(basename($real), 'bare_call_')) {
            File::delete($real);
        }
    }

    private function writeLog(?User $actor, string $source, ?int $assistantId, ?int $pathId, array $result): void
    {
        $counts = $result['counts'];
        $description = 'Deleted '.$counts['conversations'].' conversations, '.$counts['messages'].' messages, '.$counts['files'].' recording files.';
        $loggable = $assistantId ? Assistant::query()->find($assistantId) : ($pathId ? ConversationPath::query()->find($pathId) : null);
        EventLog::create([
            'user_id' => $actor?->id,
            'event_type' => 'call_records_purged',
            'description' => $description,
            'data' => EventLogger::scrub([
                'source' => $source,
                'assistant_id' => $assistantId,
                'path_id' => $pathId,
                'date_from' => $result['date_from'],
                'date_to' => $result['date_to'],
                'counts' => $counts,
            ]),
            'loggable_type' => $loggable ? $loggable::class : null,
            'loggable_id' => $loggable?->id,
        ]);
    }

    private function isLineNumber(string $last10): bool
    {
        return in_array($last10, ['7853699633', '7853691557', '8665947659'], true) || str_starts_with($last10, '866');
    }

    private function optionalInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $int = (int) $value;

        return $int > 0 ? $int : null;
    }

    private function optionalDate(mixed $value, bool $endOfDay): ?Carbon
    {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        $date = Carbon::parse($text);
        if ($endOfDay && preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
            $date = $date->endOfDay();
        }

        return $date;
    }

    private function collectAssistantIds(mixed $node, array &$ids): void
    {
        $this->walk($node, function ($value, $key) use (&$ids) {
            if (in_array((string) $key, ['assistantId', 'assistant_id', 'assistant'], true) && is_numeric($value)) {
                $ids[] = (int) $value;
            }
        });
    }

    private function walk(mixed $node, callable $visit, mixed $key = null): void
    {
        $visit($node, $key);
        if (! is_array($node)) {
            return;
        }
        foreach ($node as $childKey => $child) {
            $this->walk($child, $visit, $childKey);
        }
    }
}
