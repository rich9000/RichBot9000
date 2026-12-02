<?php

namespace App\Services\Tools;

use App\Models\Assistant;
use App\Models\McpServer;
use App\Models\Tool;
use App\Models\User;
use App\Services\CodingExecutor;
use App\Services\ConnectionExecutor;
use App\Services\Executors\AdminCallerExecutor;
use App\Services\Executors\MemoryExecutor;
use App\Services\Executors\AssistantChatExecutor;
use App\Services\Executors\ApprovalExecutor;
use App\Services\Executors\BaseToolsExecutor;
use App\Services\Executors\DisplayExecutor;
use App\Services\Executors\ContactExecutor;
use App\Services\Executors\OpenAIImageExecutor;
use App\Services\Executors\RainbowDashboardTicketExecutor;
use App\Services\Executors\RainbowExecutor;
use App\Services\Executors\RainbowKnowledgeBaseExecutor;
use App\Services\Executors\RainbowOutageExecutor;
use App\Services\Executors\RichBotExecutor;
use App\Services\Executors\MailPortalExecutor;
use App\Services\Executors\McpServerBuilderExecutor;
use App\Services\Executors\MeetingBuilderExecutor;
use App\Services\Executors\MeetingTakeawayExecutor;
use App\Services\Executors\AssistantBuilderExecutor;
use App\Services\Executors\AudioBuilderExecutor;
use App\Services\Executors\DocumentBuilderExecutor;
use App\Services\Executors\BareServerExecutor;
use App\Services\Executors\CallExecutor;
use App\Services\Executors\AppointmentBuilderExecutor;
use App\Services\Executors\ConversationListExecutor;
use App\Services\Executors\CronbotBuilderExecutor;
use App\Services\Executors\QueueBuilderExecutor;
use App\Services\Executors\IntegrationBuilderExecutor;
use App\Services\Executors\OpenAiStatusExecutor;
use App\Services\Executors\OrchestratorBuilderExecutor;
use App\Services\Executors\OrchestratorExecutor;
use App\Services\Executors\SkillBuilderExecutor;
use App\Services\Executors\AiJobExecutor;
use App\Services\Executors\PlaybookBuilderExecutor;
use App\Services\Executors\PageNoteBuilderExecutor;
use App\Services\Executors\PathBuilderExecutor;
use App\Services\Executors\PhoneTreeBuilderExecutor;
use App\Services\Executors\ProjectBuilderExecutor;
use App\Services\Executors\RemoteRichbotBuilderExecutor;
use App\Services\Executors\ScriptBuilderExecutor;
use App\Services\Executors\SmsBuilderExecutor;
use App\Services\Executors\SurveyExecutor;
use App\Services\Executors\ToolGroupBuilderExecutor;
use App\Services\Executors\ToolsBuilderExecutor;
use App\Services\Executors\TwilioStatusExecutor;
use App\Services\Executors\UserBuilderExecutor;
use App\Services\Executors\WeatherExecutor;
use App\Services\Executors\WebsocketControlExecutor;
use App\Services\ToolExecutor;
use App\Services\UsageContext;
use Illuminate\Support\Facades\Log;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;

class ToolDispatcher
{
    /** File and code-generation methods on ToolExecutor and CodingExecutor. */
    public const ADMIN_ONLY_METHODS = [
        'read_file', 'write_file', 'put_text', 'delete_file', 'list_files', 'list_folders',
        'create_directory', 'delete_directory', 'move_file', 'copy_file', 'search_files',
        'create_migration', 'create_model', 'create_controller', 'create_api_routes',
        'create_frontend_component', 'create_test', 'create_project_skeleton',
    ];

    /**
     * @return array<int, class-string>
     */
    public static function executorClassNames(): array
    {
        return [
            BaseToolsExecutor::class,
            DisplayExecutor::class,
            ContactExecutor::class,
            ApprovalExecutor::class,
            RichBotExecutor::class,
            WeatherExecutor::class,
            ToolExecutor::class,
            CodingExecutor::class,
            OpenAIImageExecutor::class,
            WebsocketControlExecutor::class,
            SurveyExecutor::class,
            AssistantBuilderExecutor::class,
            ToolsBuilderExecutor::class,
            CronbotBuilderExecutor::class,
            QueueBuilderExecutor::class,
            ProjectBuilderExecutor::class,
            MeetingBuilderExecutor::class,
            MeetingTakeawayExecutor::class,
            AppointmentBuilderExecutor::class,
            IntegrationBuilderExecutor::class,
            PageNoteBuilderExecutor::class,
            ToolGroupBuilderExecutor::class,
            PathBuilderExecutor::class,
            PhoneTreeBuilderExecutor::class,
            SmsBuilderExecutor::class,
            RemoteRichbotBuilderExecutor::class,
            ConversationListExecutor::class,
            UserBuilderExecutor::class,
            AudioBuilderExecutor::class,
            DocumentBuilderExecutor::class,
            ScriptBuilderExecutor::class,
            BareServerExecutor::class,
            CallExecutor::class,
            TwilioStatusExecutor::class,
            OpenAiStatusExecutor::class,
            OrchestratorExecutor::class,
            OrchestratorBuilderExecutor::class,
            SkillBuilderExecutor::class,
            McpServerBuilderExecutor::class,
            AiJobExecutor::class,
            PlaybookBuilderExecutor::class,
            MailPortalExecutor::class,
            ConnectionExecutor::class,
            RainbowExecutor::class,
            RainbowDashboardTicketExecutor::class,
            RainbowKnowledgeBaseExecutor::class,
            RainbowOutageExecutor::class,
            AdminCallerExecutor::class,
            MemoryExecutor::class,
            AssistantChatExecutor::class,
        ];
    }

    public static function skippedMethodNames(): array
    {
        return [
            '__construct',
            'getMethodSchema',
            'setConversation',
            'setRelayObject',
            'setUser',
            'getToken',
            'setToken',
            'login',
            'setSessionData',
            'verifyToolDb',
            'verifyToolMethods',
        ];
    }

    public function methodNameForTool(Tool $tool): string
    {
        if ($tool->executor_method) {
            return $tool->executor_method;
        }

        return strtolower(str_replace([' ', '-'], '_', $tool->name));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function execute(
        string $methodName,
        ?User $user,
        array $arguments,
        ?Assistant $assistant = null,
        $conversation = null,
        $relay = null,
        bool $adminTest = false,
        bool $skipApproval = false,
        ?McpServer $mcpServer = null,
    ) {
        $methodName = strtolower(str_replace([' ', '-'], '_', $methodName));

        if (! $user && ! $adminTest) {
            throw new RuntimeException('Tool execution requires a user.');
        }

        $toolQuery = Tool::query()
            ->where(function ($q) use ($methodName) {
                $q->where('executor_method', $methodName)
                    ->orWhere('name', $methodName)
                    ->orWhere('remote_name', $methodName);
            });
        if ($mcpServer) {
            $toolQuery->whereIn('id', $mcpServer->tools()->pluck('tools.id'));
        }
        $tool = $toolQuery->first();

        $approvals = app(ToolApprovalService::class);
        $lentByJob = false;

        if ($mcpServer && $user && ! $adminTest) {
            if (! CatalogAccess::mayUseMcpServer($user, $mcpServer)) {
                throw new RuntimeException('You are not allowed to use this MCP server.');
            }
            if (! $tool) {
                throw new RuntimeException("Tool '{$methodName}' is not published on this MCP server.");
            }
            if (! $assistant && $tool->pivot?->assistant_id) {
                $assistant = Assistant::find($tool->pivot->assistant_id);
            }
            if (! $assistant) {
                $assistantId = $mcpServer->tools()
                    ->where('tools.id', $tool->id)
                    ->first()?->pivot?->assistant_id;
                if ($assistantId) {
                    $assistant = Assistant::find($assistantId);
                }
            }
        } elseif ($assistant && $user && ! $adminTest) {
            if (! CatalogAccess::mayUseAssistant($user, $assistant)) {
                throw new RuntimeException('You are not allowed to use this assistant.');
            }

            $onAssistant = $assistant->tools()
                ->where(function ($q) use ($methodName, $tool) {
                    $q->where('tools.executor_method', $methodName)
                        ->orWhere('tools.name', $methodName)
                        ->orWhere('tools.remote_name', $methodName);
                    if ($tool) {
                        $q->orWhere('tools.id', $tool->id);
                    }
                })
                ->exists();

            if (! $onAssistant && $conversation instanceof \App\Models\Conversation) {
                $lentByJob = app(\App\Services\PlaybookToolAccess::class)->isScopedTool($conversation, $assistant, $tool);
            }
            if (! $onAssistant && ! $lentByJob) {
                $lentByJob = app(\App\Services\AssistantSkills::class)->lendsTool($assistant, $tool);
            }

            if (! $onAssistant
                && ! $lentByJob
                && ! app(\App\Services\OrchestratorService::class)->isMetaTool($methodName)
                && ! app(\App\Services\AiJobService::class)->isMetaTool($methodName)
            ) {
                throw new RuntimeException("Tool '{$methodName}' is not attached to this assistant.");
            }
        }

        // A tool lent by a playbook job or a skill has no assistant_tool row, so use the tool's own approval setting.
        $needsApproval = $tool && ($lentByJob
            ? (bool) $tool->requires_approval
            : $approvals->needsApproval($tool, $assistant));

        $surveyMethod = $tool?->executor_method ?: $methodName;
        if ($needsApproval && $this->ownerRecordingOwnSurvey($surveyMethod, $arguments, $user)) {
            $needsApproval = false;
        }

        if ($tool && ! $skipApproval && ! $adminTest && $needsApproval) {
            return $approvals->queue($tool, $arguments, $user, $assistant, $conversation);
        }

        if ($tool && $tool->source === 'mcp') {
            return app(McpClient::class)->callTool($tool, $arguments);
        }

        $conversationId = is_object($conversation) ? ($conversation->id ?? null) : null;

        return UsageContext::using($user?->id, $conversationId ? (string) $conversationId : null, function () use ($methodName, $user, $arguments, $assistant, $conversation, $relay, $adminTest, $skipApproval, $mcpServer, $tool) {

        $executor = null;
        $executorClass = $tool?->executor_class;

        $phpMethod = $methodName;
        if ($tool) {
            $mapped = $this->methodNameForTool($tool);
            if ($mapped) {
                $phpMethod = strtolower(str_replace([' ', '-'], '_', $mapped));
            }
        }

        if ($executorClass && class_exists($executorClass) && method_exists($executorClass, $phpMethod)) {
            $executor = $this->instantiateExecutor($executorClass, $user, $conversation);
        } else {
            foreach ($this->executorsForUser($user, $conversation) as $instance) {
                if (method_exists($instance, $phpMethod)) {
                    $executor = $instance;
                    $executorClass = get_class($instance);
                    break;
                }
            }
        }

        if ($executor === null) {
            throw new RuntimeException("Tool method '{$methodName}' not found in any executor.");
        }

        // File and code-writing tools touch the server's files. Admins only, whoever attached them.
        if (in_array($executorClass, [\App\Services\ToolExecutor::class, \App\Services\CodingExecutor::class], true)
            && in_array($phpMethod, self::ADMIN_ONLY_METHODS, true)
            && ! CatalogAccess::isCatalogAdmin($user)) {
            throw new RuntimeException('Only admins can use this tool.');
        }

        if (method_exists($executor, 'setConversation') && $conversation) {
            $executor->setConversation($conversation);
        }
        if (method_exists($executor, 'setAssistant') && $assistant) {
            $executor->setAssistant($assistant);
        }
        if (method_exists($executor, 'setRelayObject') && $relay) {
            $executor->setRelayObject($relay);
        }

        Log::info('[ToolDispatcher] Executing', [
            'tool' => $tool?->name ?? $methodName,
            'method' => $phpMethod,
            'executor' => $executorClass,
            'user_id' => $user?->id,
            'assistant_id' => $assistant?->id,
        ]);

        return $executor->{$phpMethod}($arguments);
        });
    }

    /**
     * @return array<int, object>
     */
    public function executorsForUser(?User $user, $conversation = null): array
    {
        $instances = [];
        foreach (self::executorClassNames() as $class) {
            $instances[] = $this->instantiateExecutor($class, $user, $conversation);
        }

        return $instances;
    }

    /**
     * @param  class-string  $class
     */
    public function instantiateExecutor(string $class, ?User $user, $conversation = null): object
    {
        $ref = new ReflectionClass($class);
        $ctor = $ref->getConstructor();
        if ($ctor === null || $ctor->getNumberOfParameters() === 0) {
            return $ref->newInstance();
        }

        $first = $ctor->getParameters()[0];
        if ($first->getName() === 'conversation') {
            return $ref->newInstance($conversation);
        }

        $type = $first->getType();
        if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
            if (is_a($type->getName(), User::class, true)) {
                return $ref->newInstance($user);
            }
        }

        return $ref->newInstance($user);
    }

    private function ownerRecordingOwnSurvey(string $method, array $arguments, ?User $user): bool
    {
        if (! $user || ! in_array($method, ['survey_start', 'survey_answer_submit', 'survey_complete'], true)) {
            return false;
        }
        $contactId = $arguments['contact_id'] ?? null;
        if (! $contactId) {
            return false;
        }

        return \App\Models\ContactGroup::query()
            ->where('contact_id', $contactId)
            ->where('groupable_type', User::class)
            ->where('groupable_id', $user->id)
            ->exists();
    }
}
