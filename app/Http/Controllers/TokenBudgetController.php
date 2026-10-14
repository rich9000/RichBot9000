<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\StripeGateway;
use App\Services\TokenBudget;
use App\Models\TokenLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

class TokenBudgetController extends Controller
{
    public function packs(StripeGateway $stripe): JsonResponse
    {
        $enabled = $stripe->purchasesEnabled();

        return response()->json([
            'purchases_enabled' => $enabled,
            'stripe_key' => $enabled ? $stripe->publishableKey() : null,
            'packs' => TokenBudget::packs(),
        ]);
    }

    public function createPurchase(Request $request, StripeGateway $stripe): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }
        if (! $stripe->purchasesEnabled()) {
            return response()->json(['message' => 'Purchases unavailable.'], 503);
        }

        $data = $request->validate([
            'pack_id' => 'required|string|max:32',
        ]);
        $pack = TokenBudget::pack($data['pack_id']);
        if (! $pack || $pack['tokens'] < 1 || $pack['price_cents'] < 1) {
            return response()->json(['message' => 'Unknown token pack.'], 422);
        }

        try {
            $intent = $stripe->createPaymentIntent([
                'amount' => $pack['price_cents'],
                'currency' => 'usd',
                'metadata' => [
                    'user_id' => (string) $user->id,
                    'pack_id' => $pack['id'],
                    'type' => 'token_purchase',
                ],
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => 'Could not start checkout.'], 502);
        }

        return response()->json([
            'client_secret' => $intent->client_secret ?? null,
            'payment_intent_id' => $intent->id ?? null,
            'pack' => $pack,
        ]);
    }

    public function confirmPurchase(Request $request, StripeGateway $stripe): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }
        if (! $stripe->purchasesEnabled()) {
            return response()->json(['message' => 'Purchases unavailable.'], 503);
        }

        $data = $request->validate([
            'payment_intent_id' => 'required|string|max:64',
        ]);

        try {
            $intent = $stripe->retrievePaymentIntent($data['payment_intent_id']);
        } catch (Throwable $e) {
            return response()->json(['message' => 'Could not verify payment.'], 502);
        }

        $status = (string) ($intent->status ?? '');
        if ($status !== 'succeeded') {
            return response()->json(['message' => 'Payment has not succeeded.'], 422);
        }

        $meta = $intent->metadata ?? [];
        if (is_object($meta)) {
            $meta = json_decode(json_encode($meta), true) ?: [];
        }
        $metaUser = $meta['user_id'] ?? null;
        $metaType = $meta['type'] ?? null;
        $metaPack = $meta['pack_id'] ?? null;
        if ((string) $metaUser !== (string) $user->id) {
            return response()->json(['message' => 'Payment does not belong to this account.'], 403);
        }
        if ((string) $metaType !== 'token_purchase') {
            return response()->json(['message' => 'That payment is not a token purchase.'], 422);
        }

        $pack = TokenBudget::pack((string) $metaPack);
        if (! $pack) {
            return response()->json(['message' => 'Unknown token pack.'], 422);
        }

        $budget = TokenBudget::creditPurchase($user, $pack, (string) $intent->id);

        return response()->json([
            'budget' => $budget,
            'ledger' => TokenLedger::rowsForUser((int) $user->id),
        ]);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->ensureAdmin($request);
        $data = $request->validate([
            'monthly_allotment' => 'nullable|integer|min:0',
            'unlimited' => 'sometimes|boolean',
        ]);

        $fields = [];
        if (array_key_exists('monthly_allotment', $data)) {
            $fields['monthly_allotment'] = $data['monthly_allotment'];
        }
        if (array_key_exists('unlimited', $data)) {
            $fields['unlimited'] = (bool) $data['unlimited'];
        }
        $budget = TokenBudget::setAllotment($user, $fields);

        return response()->json([
            'budget' => $budget,
            'ledger' => TokenLedger::rowsForUser((int) $user->id),
        ]);
    }

    public function grant(Request $request, User $user): JsonResponse
    {
        $this->ensureAdmin($request);
        $data = $request->validate([
            'tokens' => 'required|integer',
            'note' => 'nullable|string|max:255',
        ]);

        try {
            $budget = TokenBudget::grant($user, (int) $data['tokens'], $data['note'] ?? null, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'budget' => $budget,
            'ledger' => TokenLedger::rowsForUser((int) $user->id),
        ]);
    }

    private function ensureAdmin(Request $request): void
    {
        if (! $request->user()?->isAdmin()) {
            abort(403, 'Admin required.');
        }
    }
}
