<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\TokenLedger;
use App\Models\UsageEvent;
use App\Services\TokenBudget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UsageController extends Controller
{
    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        return response()->json($this->payload((int) $user->id, false));
    }

    public function admin(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $since = TokenBudget::currentPeriodStart();
        $data = $this->payload(null, true, $since);
        $data['period'] = [
            'start' => $since,
            'label' => 'This month',
        ];
        $data['lifetime'] = UsageEvent::siteTotals();
        $data['assistants'] = UsageEvent::statsByAssistant($since);
        $data['subjects'] = UsageEvent::statsBySubject($since);
        $data['users'] = UsageEvent::statsByUser($since);
        $data['unattributed'] = UsageEvent::unattributedTotals($since);
        $ids = array_values(array_filter(array_map(fn ($row) => $row['user_id'] ?? null, $data['users'])));
        $budgets = TokenBudget::snapshotsForUserIds($ids);
        $data['users'] = array_map(function ($row) use ($budgets) {
            $id = $row['user_id'] ?? null;
            if ($id && isset($budgets[$id])) {
                $row['remaining'] = $budgets[$id]['remaining'];
                $row['unlimited'] = $budgets[$id]['unlimited'];
                $row['rollover_balance'] = $budgets[$id]['rollover_balance'] ?? 0;
            }

            return $row;
        }, $data['users']);

        return response()->json($data);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(?int $userId, bool $site, ?string $since = null): array
    {
        $payload = [
            'usage' => UsageEvent::breakdown($site ? null : $userId, $since),
            'conversation_tokens' => $site
                ? Conversation::tokenTotals()
                : Conversation::tokenStatsForUser($userId),
            'conversations' => UsageEvent::conversationRows($site ? null : $userId, $site ? 50 : 40, $since),
        ];
        if ($userId) {
            $payload['budget'] = TokenBudget::snapshot($userId);
            $payload['ledger'] = TokenLedger::rowsForUser($userId);
        }

        return $payload;
    }

    private function ensureAdmin(Request $request): void
    {
        if (! $request->user()?->isAdmin()) {
            abort(403, 'Admin required.');
        }
    }
}
