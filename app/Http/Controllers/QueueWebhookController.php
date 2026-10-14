<?php

namespace App\Http\Controllers;

use App\Models\Queue;
use App\Models\QueueItem;
use App\Services\EmailQueueProcessor;
use App\Services\QueueWebhookResponder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class QueueWebhookController extends Controller
{
    public const WAIT_SECONDS = 45;

    public function __construct(
        private EmailQueueProcessor $processor,
        private QueueWebhookResponder $responder,
    ) {
    }

    public function show(string $token): JsonResponse
    {
        $queue = $this->find($token);
        if (! $queue) {
            return response()->json(['message' => 'Unknown webhook.'], 404);
        }

        return response()->json([
            'ok' => true,
            'queue' => $queue->name,
            'is_active' => (bool) $queue->is_active,
        ]);
    }

    public function store(Request $request, string $token): JsonResponse
    {
        $queue = $this->find($token);
        if (! $queue) {
            return response()->json(['message' => 'Unknown webhook.'], 404);
        }

        $wait = $request->boolean('wait');
        $requestCallback = $this->requestCallbackUrl($request);
        $callbackUrl = $this->responder->resolveCallbackUrl($queue, $requestCallback);
        $source = $queue->callbackSource();
        $checkUrl = $source === Queue::CALLBACK_QUEUE ? null : $requestCallback;
        if ($checkUrl !== null) {
            $unsafe = $this->responder->unsafeUrlReason($checkUrl, false);
            if ($unsafe) {
                return response()->json([
                    'ok' => false,
                    'message' => $unsafe,
                ], 422);
            }
        }
        if ($wait) {
            @set_time_limit(self::WAIT_SECONDS + 15);
        }

        try {
            $item = $this->processor->ingestWebhook($queue, $request, $wait || $callbackUrl !== null);
        } catch (Throwable $e) {
            $queue->last_error = $e->getMessage();
            $queue->last_run_at = now();
            $queue->save();

            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $payload = $this->responder->present($item);
        $accepted = in_array($item->status, ['pending', 'processing'], true);

        return response()->json($payload, $accepted ? 202 : 200);
    }

    public function item(string $token, string $id): JsonResponse
    {
        $queue = $this->find($token);
        if (! $queue) {
            return response()->json(['message' => 'Unknown webhook.'], 404);
        }
        $item = $this->findItem($queue, $id);
        if (! $item) {
            return response()->json(['message' => 'Unknown item.'], 404);
        }

        return response()->json($this->responder->present($item));
    }

    private function requestCallbackUrl(Request $request): ?string
    {
        $url = trim((string) $request->input('callback_url', ''));

        return $url !== '' ? $url : null;
    }

    private function findItem(Queue $queue, string $id): ?QueueItem
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        $query = QueueItem::query()->where('queue_id', $queue->id);
        if (ctype_digit($id)) {
            $byPk = (clone $query)->where('id', (int) $id)->first();
            if ($byPk) {
                return $byPk;
            }
        }
        $candidates = array_values(array_unique(array_filter([
            $id,
            str_starts_with($id, 'wh-') ? $id : 'wh-'.$id,
            str_starts_with($id, 'wh-') ? substr($id, 3) : $id,
        ])));

        return $query->whereIn('external_id', $candidates)->first();
    }

    private function find(string $token): ?Queue
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        return Queue::query()
            ->where('type', Queue::TYPE_WEBHOOK)
            ->where('webhook_token', $token)
            ->first();
    }
}
