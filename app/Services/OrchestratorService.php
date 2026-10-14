<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\Orchestrator;
use App\Models\User;
use App\Services\Tools\CatalogAccess;
use Illuminate\Support\Collection;

class OrchestratorService
{
    public const META_TOOLS = [
        'orchestrator_list_departments',
        'orchestrator_route_to',
        'orchestrator_return_home',
        'orchestrator_show_page',
    ];

    public function isMetaTool(?string $name): bool
    {
        return $name && in_array($name, self::META_TOOLS, true);
    }

    public function findDefault(?User $user = null): ?Orchestrator
    {
        $query = Orchestrator::query()->where('is_active', true)->where('is_default', true);
        $row = $query->first();
        if ($row) {
            return $row;
        }

        return Orchestrator::query()->where('is_active', true)->where('slug', 'site-manager')->first();
    }

    public function forConversation(Conversation $conversation): ?Orchestrator
    {
        if ($conversation->orchestrator_id) {
            return $conversation->orchestrator ?: Orchestrator::find($conversation->orchestrator_id);
        }

        return null;
    }

    /**
     * Departments the user may be routed to under this orchestrator.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function departmentsFor(Orchestrator $orchestrator, User $user): Collection
    {
        $orchestrator->loadMissing(['assistants']);

        return $orchestrator->assistants
            ->filter(function (Assistant $assistant) use ($orchestrator, $user) {
                if (! $assistant->pivot?->is_active) {
                    return false;
                }
                if ($orchestrator->isPrimaryAssistant($assistant)) {
                    return false;
                }

                return CatalogAccess::mayUseAssistant($user, $assistant);
            })
            ->values()
            ->map(function (Assistant $assistant) {
                return [
                    'id' => $assistant->id,
                    'name' => $assistant->pivot->label ?: $assistant->name,
                    'handles' => $assistant->pivot->handles,
                    'default_path' => $assistant->pivot->default_path,
                    'sort_order' => (int) $assistant->pivot->sort_order,
                ];
            });
    }

    public function mayRouteTo(Orchestrator $orchestrator, User $user, int $assistantId): bool
    {
        if (! $orchestrator->hasAssistant($assistantId)) {
            return false;
        }
        if ((int) $orchestrator->primary_assistant_id === $assistantId) {
            return true;
        }
        $assistant = Assistant::find($assistantId);
        if (! $assistant) {
            return false;
        }

        return CatalogAccess::mayUseAssistant($user, $assistant);
    }

    public function route(Conversation $conversation, User $user, int $assistantId): array
    {
        $orchestrator = $this->forConversation($conversation);
        if (! $orchestrator) {
            return ['success' => false, 'error' => 'This conversation is not under an orchestrator.'];
        }
        if (! $this->mayRouteTo($orchestrator, $user, $assistantId)) {
            return ['success' => false, 'error' => 'That department is not available.'];
        }

        $jobs = app(AiJobService::class);
        $latest = $conversation->messages()->where('role', 'user')->latest('id')->value('content');
        $outboundId = is_string($latest) ? (int) $jobs->outboundAssistantId($latest) : 0;
        $wantsJob = is_string($latest) && ($jobs->plainOutboundGoal($latest) || $jobs->answerKind($latest));
        $openJob = $jobs->forConversation($conversation);
        $alreadyRunning = $openJob && $openJob->isOpen() && (int) $assistantId === $outboundId;
        if ($outboundId && $wantsJob && ! $alreadyRunning) {
            $job = $jobs->create($conversation, $user, ['goal' => $latest]);
            $call = $jobs->isCallGoal($latest);
            $message = 'This is a plain email or text. A send job is running. Do not open the Email or Surveys page. Do not create a survey. Call the send tool once and wait for the on-screen confirmation.';
            if ($call) {
                $message = 'This is a phone call. A call job is running. Do not hand it to a department with no call tool. Call call_start once and wait for the on-screen confirmation. The call does not start until the user presses Call.';
            } elseif ($jobs->imageGoal($latest)) {
                $message = 'This generates an image. Call openai_generate_image once and wait for the on-screen confirmation. Nothing is generated until the user presses Generate.';
            } elseif ($jobs->displayChangeGoal($latest)) {
                $message = 'This changes a display. Call update_display once and wait for the on-screen confirmation. The screen does not change until the user presses Update.';
            } elseif ($jobs->answerKind($latest)) {
                $message = 'Answer in a sentence from the list tool, then you may open the page. Do not say you routed them without answering.';
            }

            return [
                'success' => true,
                'message' => $message,
                'data' => $job['data'] ?? [],
            ];
        }

        $assistant = Assistant::findOrFail($assistantId);
        $conversation->assistant_id = $assistant->id;
        $conversation->save();

        $pivot = $orchestrator->assistants()->where('assistants.id', $assistant->id)->first()?->pivot;
        $path = $this->navigateIntent($conversation)
            ?: $this->normalizeAppPath($pivot?->default_path, $orchestrator);

        $conversation->addMessage('system', 'Handed off to '.$assistant->name.'.');

        return [
            'success' => true,
            'message' => 'Routed to '.$assistant->name,
            'data' => [
                'assistant_id' => $assistant->id,
                'assistant_name' => $assistant->name,
                'orchestrator_id' => $orchestrator->id,
                'navigate' => $path,
                'layout' => $path ? 'easy' : null,
            ],
        ];
    }

    public function returnHome(Conversation $conversation, User $user): array
    {
        $orchestrator = $this->forConversation($conversation);
        if (! $orchestrator || ! $orchestrator->primary_assistant_id) {
            return ['success' => false, 'error' => 'No primary assistant for this orchestrator.'];
        }
        if (! $this->mayRouteTo($orchestrator, $user, (int) $orchestrator->primary_assistant_id)) {
            return ['success' => false, 'error' => 'Primary assistant is not available.'];
        }

        $primary = Assistant::findOrFail($orchestrator->primary_assistant_id);
        $conversation->assistant_id = $primary->id;
        $conversation->save();
        $conversation->addMessage('system', 'Returned to '.$primary->name.'.');

        return [
            'success' => true,
            'message' => 'Returned to '.$primary->name,
            'data' => [
                'assistant_id' => $primary->id,
                'assistant_name' => $primary->name,
                'orchestrator_id' => $orchestrator->id,
                'navigate' => null,
                'layout' => null,
            ],
        ];
    }

    /**
     * OpenAI tool schemas to inject for the current speaker.
     *
     * @return array<int, array<string, mixed>>
     */
    public function metaToolSchemas(Conversation $conversation, Assistant $assistant): array
    {
        $orchestrator = $this->forConversation($conversation);
        if (! $orchestrator) {
            return [];
        }

        if ($orchestrator->isPrimaryAssistant($assistant)) {
            return [
                $this->schema('orchestrator_list_departments', 'List departments this Site Manager can route the user to.', [
                    'type' => 'object',
                    'properties' => (object) [],
                    'additionalProperties' => false,
                ]),
                $this->schema('orchestrator_route_to', 'Hand the conversation to a department assistant by id from the department list.', [
                    'type' => 'object',
                    'properties' => [
                        'assistant_id' => [
                            'type' => 'integer',
                            'description' => 'Department assistant id',
                        ],
                    ],
                    'required' => ['assistant_id'],
                    'additionalProperties' => false,
                ]),
                $this->schema('orchestrator_show_page', 'Switch the app workspace below chat to a path (easy layout). Use after or with routing when a page should open. Paths are SPA routes without /app, like /contacts or /bare-call. Prefer department default_path from the department list.', [
                    'type' => 'object',
                    'properties' => [
                        'path' => [
                            'type' => 'string',
                            'description' => 'App path like /admin/users or /contacts',
                        ],
                    ],
                    'required' => ['path'],
                    'additionalProperties' => false,
                ]),
            ];
        }

        if ($orchestrator->hasAssistant((int) $assistant->id)) {
            return [
                $this->schema('orchestrator_return_home', 'Return the user to the Site Manager / primary orchestrator assistant.', [
                    'type' => 'object',
                    'properties' => (object) [],
                    'additionalProperties' => false,
                ]),
                $this->schema('orchestrator_show_page', 'Switch the app workspace below chat to a path (easy layout). Paths are SPA routes without /app, like /contacts/12 or /admin/paths.', [
                    'type' => 'object',
                    'properties' => [
                        'path' => [
                            'type' => 'string',
                            'description' => 'App path like /admin/users or /contacts',
                        ],
                    ],
                    'required' => ['path'],
                    'additionalProperties' => false,
                ]),
            ];
        }

        return [];
    }

    /**
     * SPA paths are relative to /app. Strip /app and map old slugs.
     */
    public function normalizeAppPath(?string $path, ?Orchestrator $orchestrator = null): ?string
    {
        $raw = str_replace('\\', '', trim((string) $path));
        if ($raw === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $raw)) {
            $parts = parse_url($raw);
            $raw = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        }
        $raw = preg_replace('#^(?:/app)+(?=/|$)#i', '', $raw) ?? $raw;
        if ($raw === '' || $raw === '/') {
            $raw = '/';
        }

        $q = strpos($raw, '?');
        $pathname = $q === false ? $raw : substr($raw, 0, $q);
        $search = $q === false ? '' : substr($raw, $q);
        $pathname = '/'.implode('/', array_values(array_filter(explode('/', $pathname), fn ($part) => $part !== '')));

        $aliases = [
            '/call' => '/bare-call',
            '/phone-call' => '/bare-call',
            '/image-generator' => '/images',
            '/images-generator' => '/images',
            '/my-assistants' => '/assistants',
            '/my-tools' => '/tools',
            '/assistant/chat' => '/chat',
            '/admin/conversation-paths' => '/admin/paths',
            '/admin/phone-trees' => '/admin/paths',
            '/admin/sms' => '/admin/twilio-status?tab=sms',
            '/sms' => '/admin/twilio-status?tab=sms',
            '/sms-messages' => '/admin/twilio-status?tab=sms',
            '/updates' => '/feeds/updates',
        ];
        $mapped = $aliases[$pathname] ?? $pathname;
        if (str_contains($mapped, '?')) {
            return $mapped;
        }

        return $mapped.$search;
    }

    /**
     * Resolve a guessed name or path against the roster.
     */
    public function resolveNavigatePath(string $path, Orchestrator $orchestrator, ?User $user = null): ?string
    {
        $named = $this->namedNavigatePath($path);
        if ($named) {
            return $named;
        }

        $trimmed = trim($path);
        if ($user && $trimmed !== '' && ! str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, 'http')) {
            $needle = strtolower($trimmed);
            $match = $this->departmentsFor($orchestrator, $user)->first(function ($dept) use ($needle) {
                return strtolower((string) ($dept['name'] ?? '')) === $needle
                    || strtolower(trim((string) ($dept['default_path'] ?? ''), '/')) === $needle;
            });
            if (! empty($match['default_path'])) {
                return $this->normalizeAppPath($match['default_path']) ?: $match['default_path'];
            }
        }

        return $this->normalizeAppPath($path);
    }

    /**
     * When the user asked to open a named page, that name wins over a nearby department path.
     */
    public function navigateIntent(?Conversation $conversation): ?string
    {
        if (! $conversation) {
            return null;
        }
        $content = $conversation->messages()->where('role', 'user')->latest('id')->value('content');
        if (! is_string($content)) {
            return null;
        }
        $content = str_ireplace(
            ['opne', 'apointments', 'appoinments', 'asisstants', 'assitants'],
            ['open', 'appointments', 'appointments', 'assistants', 'assistants'],
            $content
        );
        if (preg_match('/display settings/i', $content)) {
            $displayId = \App\Models\Display::query()->where('user_id', $conversation->user_id)->orderBy('id')->value('id');

            return $displayId ? '/displays/'.$displayId.'?panel=settings' : '/displays?panel=settings';
        }
        if (! preg_match('/\b(open|show|go to)\b/i', $content)) {
            return null;
        }
        $meeting = $this->meetingNavigatePath($content);
        if ($meeting) {
            return $meeting;
        }

        return $this->namedNavigatePath($content);
    }

    private function meetingNavigatePath(string $content): ?string
    {
        if (! preg_match('/\bmeeting\b/i', $content)) {
            return null;
        }
        $needle = strtolower($content);
        $bestId = null;
        $bestLen = 0;
        foreach (Meeting::query()->orderByDesc('id')->limit(80)->get(['id', 'title']) as $meeting) {
            $title = strtolower(trim((string) $meeting->title));
            if (strlen($title) < 4 || ! str_contains($needle, $title)) {
                continue;
            }
            if (strlen($title) > $bestLen) {
                $bestId = $meeting->id;
                $bestLen = strlen($title);
            }
        }

        return $bestId ? '/meetings/'.$bestId : null;
    }

    /**
     * Page names that are not a 1:1 department, or that collide with another roster row.
     */
    private function namedNavigatePath(string $path): ?string
    {
        $needle = strtolower(trim($path));
        $needle = preg_replace('#^https?://[^/]+#', '', $needle) ?? $needle;
        $needle = preg_replace('#^/app(?:/app)*#', '', $needle) ?? $needle;
        $needle = trim(str_replace(['-', '_'], ' ', $needle), '/');
        $needle = preg_replace('/\b(the|a|an|page|open|show|go to|please)\b/', ' ', $needle) ?? $needle;
        $needle = trim(preg_replace('/\s+/', ' ', $needle) ?? $needle);

        $aliases = [
            'assistant chat' => '/chat',
            'main chat' => '/chat',
            'my tools' => '/tools',
            'admin tools' => '/admin/tools',
            'catalog tools' => '/admin/tools',
            'admin assistants' => '/admin/assistants',
            'my assistants' => '/assistants',
            'my appointments' => '/appointments',
            'appointments' => '/appointments',
            'create cronbot' => '/cronbots/create',
            'create cronbots' => '/cronbots/create',
            'new cronbot' => '/cronbots/create',
            'add cronbot' => '/cronbots/create',
            'blackjack test' => '/',
            'blackjack' => '/',
        ];
        if (isset($aliases[$needle])) {
            return $aliases[$needle];
        }
        foreach ($aliases as $key => $dest) {
            if (str_contains($needle, $key)) {
                return $dest;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function schema(string $name, string $description, array $parameters): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => $parameters,
            ],
        ];
    }
}
