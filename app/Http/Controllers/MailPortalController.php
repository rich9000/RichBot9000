<?php

namespace App\Http\Controllers;

use App\Models\ToolApproval;
use App\Services\MailPortalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class MailPortalController extends Controller
{
    public function __construct(private MailPortalService $mail)
    {
    }

    public function overview(): JsonResponse
    {
        $this->ensureAdmin();
        try {
            if (! $this->mail->configured()) {
            return response()->json([
                'configured' => false,
                'reachable' => false,
                'base_url' => config('services.mail_portal.url'),
                'managed_domains' => $this->mail->managedDomainNames(),
                'domains' => [],
                'addresses' => [],
                'outbound' => $this->outboundLog(),
                'error' => 'Mail portal is not configured. Set MAIL_PORTAL_API_URL and MAIL_PORTAL_TOKEN.',
            ]);
            }

            $overview = $this->mail->overview();
            $overview['outbound'] = $this->outboundLog();

            return response()->json($overview);
        } catch (RuntimeException $e) {
            return response()->json([
                'configured' => $this->mail->configured(),
                'reachable' => false,
                'base_url' => config('services.mail_portal.url'),
                'managed_domains' => $this->mail->managedDomainNames(),
                'domains' => [],
                'addresses' => [],
                'outbound' => $this->outboundLog(),
                'error' => MailPortalService::redactSecrets($e->getMessage()),
            ], $this->mail->configured() ? 200 : 502);
        }
    }

    public function storeMailbox(Request $request): JsonResponse
    {
        $this->ensureAdmin();
        $validated = $request->validate([
            'domain' => 'required|string|max:255',
            'local_part' => 'required|string|max:64',
            'password' => 'nullable|string|min:8|max:128',
            'name' => 'nullable|string|max:255',
        ]);

        try {
            return response()->json($this->mail->createMailbox($validated), 201);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function updateMailbox(Request $request): JsonResponse
    {
        $this->ensureAdmin();
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'nullable|string|min:8|max:128',
            'name' => 'nullable|string|max:255',
        ]);

        try {
            return response()->json($this->mail->updateMailbox($validated));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $this->ensureAdmin();
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'nullable|string|min:8|max:128',
        ]);

        try {
            return response()->json($this->mail->resetMailboxPassword(
                $validated['email'],
                $validated['password'] ?? null
            ));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroyMailbox(Request $request): JsonResponse
    {
        $this->ensureAdmin();
        $request->merge([
            'email' => $request->input('email') ?: $request->query('email'),
        ]);
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        try {
            return response()->json($this->mail->deleteMailbox($validated['email']));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function messages(Request $request): JsonResponse
    {
        $this->ensureAdmin();
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'id' => 'nullable|string|max:128',
            'limit' => 'nullable|integer|min:1|max:100',
        ]);

        try {
            if (! empty($validated['id'])) {
                return response()->json([
                    'message' => $this->mail->getMessage(
                        $validated['email'],
                        $validated['password'],
                        $validated['id']
                    ),
                ]);
            }

            return response()->json([
                'messages' => $this->mail->listMessages(
                    $validated['email'],
                    $validated['password'],
                    $validated['limit'] ?? 25
                ),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Recent gated sends that were approved. Recipient and subject stay on the first screen.
     *
     * @return array<int, array{id: int, to: string, subject: string, at: string|null}>
     */
    private function outboundLog(): array
    {
        return ToolApproval::query()
            ->whereIn('tool_name', ['send_email', 'email_rich'])
            ->where('status', 'approved')
            ->orderByDesc('id')
            ->limit(15)
            ->get()
            ->map(function (ToolApproval $row) {
                $args = is_array($row->arguments) ? $row->arguments : [];
                $to = (string) ($args['to'] ?? '');
                if ($to === '' && $row->tool_name === 'email_rich') {
                    $to = 'richcarroll@gmail.com';
                }

                return [
                    'id' => $row->id,
                    'to' => $to,
                    'subject' => (string) ($args['subject'] ?? ''),
                    'at' => optional($row->resolved_at)->toIso8601String(),
                ];
            })
            ->all();
    }

    private function ensureAdmin(): void
    {
        if (! request()->user()?->isAdmin()) {
            abort(403, 'Admin required.');
        }
    }
}
