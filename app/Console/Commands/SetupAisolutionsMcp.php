<?php

namespace App\Console\Commands;

use App\Models\AiModel;
use App\Models\Assistant;
use App\Models\Orchestrator;
use App\Models\Parameter;
use App\Models\Role;
use App\Models\Skill;
use App\Models\SkillGroup;
use App\Models\Tool;
use App\Models\ToolGroup;
use App\Models\User;
use App\Services\Executors\McpServerBuilderExecutor;
use App\Services\Executors\OrchestratorBuilderExecutor;
use App\Services\Executors\PathBuilderExecutor;
use App\Services\Executors\SkillBuilderExecutor;
use App\Services\Tools\McpServerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SetupAisolutionsMcp extends Command
{
    protected $signature = 'aisolutions:setup-mcp {--no-mint : Do not mint a bearer token}';

    protected $description = 'Create the AI Solutions KC RichBot user, assistants, and MCP server';

    public function handle(McpServerService $servers): int
    {
        $user = User::query()->where('email', 'aisolutionskc@richbot9000.com')->first();
        if (! $user) {
            $attrs = [
                'name' => 'AI Solutions KC',
                'email' => 'aisolutionskc@richbot9000.com',
                'password' => Str::password(40),
                'email_verified_at' => now(),
            ];
            if (Schema::hasColumn('users', 'username')) {
                $attrs['username'] = 'aisolutionskc';
            }
            $user = User::create($attrs);
            $this->info('Created user '.$user->id);
        }
        if (! $user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
        $roleIds = [];
        foreach (['user', 'surveys_user', 'remote_richbot_user'] as $roleName) {
            $role = Role::query()->whereRaw('LOWER(name) = ?', [$roleName])->first();
            if (! $role) {
                $role = Role::unguarded(fn () => Role::query()->create(['name' => $roleName]));
            }
            $roleIds[] = $role->id;
        }
        $user->roles()->syncWithoutDetaching($roleIds);

        $toolIds = $this->ensureTools();
        $group = ToolGroup::query()->firstOrCreate(
            ['name' => 'AI Solutions desk'],
            [
                'description' => 'This account only. Assistants, cronbots, conversation paths, skills, and the rest of its own menu.',
                'type' => ToolGroup::TYPE_PERSONAL,
                'user_id' => $user->id,
            ]
        );
        $group->tools()->syncWithoutDetaching($toolIds);
        $user->toolGroups()->syncWithoutDetaching([$group->id]);

        $modelId = AiModel::query()->where('name', 'like', 'gpt-%')->orderBy('id')->value('id')
            ?? Assistant::query()->whereNotNull('model_id')->value('model_id');

        $operator = $this->assistant($user, 'AI Solutions Operator', $modelId, implode("\n", [
            'You run the AI Solutions KC account in RichBot.',
            'You manage this account only. Read the skill index, then fetch the skill that matches.',
            'Conversation paths are the flows. Phone trees are not part of this account.',
            'Do not place a call, send a survey, or stop the bare server unless someone asked.',
            'Do not change another account\'s records.',
        ]), $this->deskToolNames(), [
            'survey_campaign_contacts_add',
            'survey_campaign_update',
            'survey_campaign_start',
            'survey_oneshot_send',
        ]);

        $paths = $this->assistant($user, 'Conversation Paths', $modelId, implode("\n", [
            'You manage conversation paths for the AI Solutions KC account.',
            'List paths before you change one. Create and update only paths this account owns.',
            'A path is the phone and chat flow. It is not a phone tree.',
            'Search skills before you change a live path.',
        ]), [
            'path_list', 'path_get', 'path_create', 'path_update', 'path_delete',
            'skill_search', 'skill_get',
        ]);

        $orchestrator = Orchestrator::query()->where('user_id', $user->id)->where('name', 'AI Solutions Desk')->first();
        if (! $orchestrator) {
            $orchestrator = Orchestrator::create([
                'user_id' => $user->id,
                'name' => 'AI Solutions Desk',
                'slug' => 'ai-solutions-desk',
                'description' => 'Front desk for the AI Solutions KC account. Operator runs the account. Conversation Paths edits the flows.',
                'primary_assistant_id' => $operator->id,
                'is_active' => true,
                'is_default' => false,
            ]);
        } else {
            $orchestrator->primary_assistant_id = $operator->id;
            $orchestrator->is_active = true;
            $orchestrator->save();
        }
        $orchestrator->assistants()->syncWithoutDetaching([
            $paths->id => [
                'label' => 'Conversation paths',
                'handles' => 'conversation paths, inbound numbers, voice and chat flows',
                'default_path' => '/paths',
                'sort_order' => 1,
                'is_active' => true,
            ],
        ]);

        $desk = $this->skillGroup($user, 'Desk', 'How to run this account.');
        $pathGroup = $this->skillGroup($user, 'Conversation paths', 'How to change a path without touching another account.');
        $this->skill($user, 'Run the AI Solutions desk', 'Search skills, then change only this account.', implode("\n", [
            'This account is AI Solutions KC inside RichBot.',
            'Use assistant, cronbot, tool, orchestrator, and skill tools for the account.',
            'Use conversation path tools for the flows. Do not use phone-tree tools.',
            'Search skills, then fetch the one you will follow.',
            'A send or other gated write still waits for approval.',
        ]), $desk);
        $this->skill($user, 'Change a conversation path', 'List this account\'s paths, then edit the one that matches.', implode("\n", [
            'Call path_list first. You only see paths this account owns.',
            'Read path_get before path_update. path_get returns the nodes.',
            'Create a path when none matches. Set the inbound number only when you know the DID.',
            'To change the graph, fetch the skill "Conversation path nodes", edit that JSON, and pass it as nodes to path_update.',
            'Do not delete a path that is taking live calls unless you were asked to.',
        ]), $pathGroup);
        $this->skill($user, 'Conversation path nodes', 'Node types for a path graph. Fetch this before path_update nodes.', implode("\n", [
            'A path is a list of nodes. Each node has id, type, subtype, content, and options.',
            'Entry: root, chat, twilioInbound, twilioOutbound.',
            'Talk: say, play, assistant.',
            'Tools: assistantTool runs a tool. script runs a script.',
            'Branch: user decision (dtmf, realtime, askandwait, sms, email) or conditional (valueExists, hasProperty, propertyEquals, script).',
            'Send: sms, email. Call control: wait, transfer, hangup.',
            'path_get returns the current nodes. Change a copy and send the whole array back. Do not invent a node type that is not in this list.',
            'The page /app/paths is the same graph. Phone trees are not this.',
        ]), $pathGroup);
        $look = $this->skillGroup($user, 'Look around', 'How to read this account\'s calls, meetings, content, and connections.');
        $sheets = [
            ['Look at calls and conversations', 'Read calls and chats for this account.', "call_options lists what this account can call.\nconversation_list lists this account's chats.\nDo not start a call unless someone asked."],
            ['Appointments and meetings', 'Read and edit this account\'s calendar.', "appointment_list and meeting_list show this account only.\nCreate or update when asked. Do not send an invite unless asked."],
            ['Surveys', 'Build and send this account\'s surveys.', "survey_list and survey_get show this account's surveys.\nCreate with survey_create, then survey_question_create for each question.\nMake a campaign with survey_campaign_create. Add people with survey_user_contacts_create or survey_user_contacts_search, then survey_campaign_contacts_add.\nWhen someone asks to send, use survey_oneshot_send for one person, or survey_campaign_start with channel email, sms, or phone.\nThose sends run immediately for this account. Do not send unless someone asked."],
            ['Documents and images', 'This account\'s documents and image generator.', "document_list is this account's files. document_create stores text.\nopenai_generate_image makes a picture for this account.\nA document can also be attached to an MCP server as a resource."],
            ['Live display', 'Push a screen this account owns.', "list_displays, then get_display or update_display.\nHTML stays on that display. Do not put the HTML in chat."],
            ['Queues, projects, assistants, cronbots', 'The automation this account owns.', "queue_list, project_list, assistant_list, and cronbot_list are this account only.\nCreate an assistant with assistant_create, then attach tools with assistant_tools_set. The tool must already be in this account's tool group.\nTools attached to an assistant are published on every MCP server that includes that assistant."],
            ['Integrations and MCP servers', 'Connections this account can add.', "integration_list shows this account's integrations. Do not delete one until someone reviews whether it is useful.\nmcp_server_list shows servers this account owns. mcp_server_create adds one. Pass assistant_ids to publish those assistants, and tool_names for extra tools.\nmcp_server_update changes the same fields. mcp_server_prompt_set edits one assistant's prompt on that server, attaches tool_names to that assistant, and attaches document_ids as docs.\nmcp_server_add_resource adds a text note, a dynamic tool, or a document.\nMint the bearer on the MCP servers page and do not paste it into chat.\nA dynamic resource runs a tool when it is read. The skill index resource runs skill_search."],
            ['Remote RichBots', 'Devices this account can see.', "remote_richbot_list shows this account's devices.\nDo not send a command or start playback unless someone asked."],
            ['Playbooks and tool groups', 'This account\'s playbooks and groups.', "playbook_list and tool_group_list show rows this account owns, not the whole catalog.\nA new tool group is personal. You can attach tools this account already has.\nTo make a new playbook, call run_playbook with playbook make_a_playbook and assistant_id of Playbook expert. Read Think through a goal, Choose the assistant for a step, and Write a playbook first.\nTools named on a step are the tools that step needs. Set grant_tools and enforce_tools so the run attaches them when this account already has them, and waits if one is still missing."],
            ['Bare server status', 'See if the voice server is up. Do not stop it.', "bare_server_status says whether bare:server is running.\nThis account cannot start, stop, or restart it. That drops live calls for everyone."],
        ];
        foreach ($sheets as [$name, $summary, $body]) {
            $this->skill($user, $name, $summary, $body, $look);
        }
        $operator->skillGroups()->syncWithoutDetaching([$desk->id, $pathGroup->id, $look->id]);
        $paths->skillGroups()->syncWithoutDetaching([$pathGroup->id]);
        $playbookSkill = app(\App\Services\PlaybookSkill::class);
        $playbookSkill->ensure($user, $operator);
        $playbookSkill->ensure($user, $paths);
        app(\App\Services\PlaybookAuthoring::class)->ensure($user, $operator);

        $slug = 'aisolutions-kc-richbot900-management';
        $server = \App\Models\McpServer::query()
            ->where('user_id', $user->id)
            ->whereIn('slug', ['aisolutions-kc', $slug])
            ->first();
        $payload = [
            'name' => $slug,
            'slug' => $slug,
            'description' => 'MCP for the AI Solutions KC account. Its own menu: assistants, cronbots, conversation paths, skills, and the records it owns. Not phone trees. Not another account.',
            'status' => 'active',
            'expose_tools' => true,
            'expose_prompts' => true,
            'expose_resources' => true,
            'orchestrator_id' => $orchestrator->id,
            'assistant_ids' => [$operator->id, $paths->id],
            'extra_tool_ids' => array_values($toolIds),
        ];
        if (! $server) {
            $server = $servers->create($user, $payload);
            $this->info('Created MCP server '.$server->id);
        } else {
            $server = $servers->update($user, $server, $payload);
        }
        $guide = implode("\n", [
            'This connection is the AI Solutions KC user in RichBot.',
            'It sees that user\'s own calls, appointments, meetings, surveys, conversations, paths, documents, images, displays, assistants, cronbots, queues, tools, projects, integrations, MCP servers, remote RichBots, orchestrators, playbooks, and tool groups.',
            'Conversation paths are the phone and chat flows. Phone trees are not part of this connection.',
            'Bare server access is status only. Do not expect start or stop.',
            'Read the resource "Skill index" for the current list of skill names and summaries.',
            'Then call skill_get for the one you will follow. Do not load every skill body at once.',
            'A text resource can hold one instruction. A dynamic resource runs a tool when it is read. A document resource points at one of this account\'s documents.',
            'The skill index is the dynamic resource. skill_search and skill_get stay the way to open one skill.',
        ]);
        $existingGuide = $server->resources()->where('name', 'How this account works')->first();
        if (! $existingGuide) {
            $servers->addResource($user, $server, [
                'kind' => 'text',
                'name' => 'How this account works',
                'description' => 'What the AI Solutions KC connection can change',
                'mime' => 'text/plain',
                'body' => $guide,
            ]);
        } else {
            $existingGuide->body = $guide;
            $existingGuide->save();
        }
        if ($server->resources()->where('name', 'Skill index')->doesntExist()) {
            $search = Tool::query()->where('name', 'skill_search')->first();
            if ($search) {
                $servers->addResource($user, $server, [
                    'kind' => 'dynamic',
                    'name' => 'Skill index',
                    'description' => 'Current skill names and summaries for this account. Fetch one skill with skill_get.',
                    'tool_id' => $search->id,
                ]);
            }
        }

        $out = [
            'mcpServers' => [
                $slug => [
                    'url' => url('/mcp'),
                ],
            ],
            'user_id' => $user->id,
            'server_id' => $server->id,
            'orchestrator_id' => $orchestrator->id,
            'assistants' => [
                'operator' => $operator->id,
                'conversation_paths' => $paths->id,
            ],
        ];
        if (! $this->option('no-mint')) {
            $minted = $servers->mintToken($user, $server, 'aisolutions-kc-morgan');
            $out['mcpServers'][$slug]['headers'] = [
                'Authorization' => 'Bearer '.$minted['token'],
            ];
        }
        $this->line(json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    private function ensureTools(): array
    {
        $ids = [];
        $schemas = array_merge(
            (new SkillBuilderExecutor)->getMethodSchema(),
            (new OrchestratorBuilderExecutor)->getMethodSchema(),
            (new McpServerBuilderExecutor)->getMethodSchema(),
            (new PathBuilderExecutor)->getMethodSchema(),
        );
        $classes = [
            SkillBuilderExecutor::class => [
                'skill_search', 'skill_get', 'skill_create', 'skill_update',
                'skill_group_list', 'skill_group_get', 'skill_group_create', 'skill_group_update',
                'skill_attach', 'skill_group_assign',
            ],
            OrchestratorBuilderExecutor::class => ['orchestrator_list', 'orchestrator_get', 'orchestrator_create'],
            McpServerBuilderExecutor::class => [
                'mcp_server_list', 'mcp_server_get', 'mcp_server_create', 'mcp_server_update', 'mcp_server_add_resource', 'mcp_server_prompt_set',
            ],
            PathBuilderExecutor::class => ['path_list', 'path_get', 'path_create', 'path_update', 'path_delete'],
        ];
        foreach ($schemas as $def) {
            $class = null;
            foreach ($classes as $candidate => $names) {
                if (in_array($def['name'], $names, true)) {
                    $class = $candidate;
                }
            }
            $tool = Tool::query()->firstOrCreate(
                ['name' => $def['name']],
                [
                    'description' => $def['description'],
                    'strict' => true,
                    'source' => 'native',
                    'executor_class' => $class,
                    'executor_method' => $def['name'],
                    'requires_approval' => false,
                ]
            );
            $tool->description = $def['description'];
            $tool->executor_class = $class;
            $tool->executor_method = $def['name'];
            $tool->source = $tool->source ?: 'native';
            $tool->save();
            foreach ($def['parameters'] as $param) {
                Parameter::query()->updateOrCreate(
                    ['tool_id' => $tool->id, 'name' => $param['name']],
                    [
                        'type' => $param['type'],
                        'description' => $param['description'],
                        'required' => $param['required'],
                    ]
                );
            }
            $ids[] = $tool->id;
        }

        $names = $this->deskToolNames();
        foreach (Tool::query()->whereIn('name', $names)->pluck('id') as $id) {
            $ids[] = (int) $id;
        }

        return array_values(array_unique($ids));
    }

    private function assistant(User $user, string $name, $modelId, string $message, array $toolNames, array $noApproval = []): Assistant
    {
        $assistant = Assistant::query()->where('user_id', $user->id)->where('name', $name)->first();
        if (! $assistant) {
            $assistant = Assistant::create([
                'user_id' => $user->id,
                'name' => $name,
                'system_message' => $message,
                'model_id' => $modelId,
                'type' => 'assistant',
                'interactive' => true,
                'is_public' => false,
            ]);
        } else {
            $assistant->system_message = $message;
            $assistant->save();
        }
        $skip = array_fill_keys($noApproval, true);
        $toolIds = Tool::query()->whereIn('name', $toolNames)->get(['id', 'name']);
        $assistant->tools()->sync($toolIds->mapWithKeys(fn ($tool) => [
            $tool->id => ['requires_approval' => isset($skip[$tool->name]) ? false : null],
        ])->all());

        return $assistant;
    }

    private function deskToolNames(): array
    {
        return [
            'assistant_list', 'assistant_get', 'assistant_create', 'assistant_update', 'assistant_tools_set',
            'cronbot_list', 'cronbot_get', 'cronbot_create', 'cronbot_update', 'cronbot_delete',
            'tool_list', 'tool_get',
            'orchestrator_list', 'orchestrator_get', 'orchestrator_create',
            'skill_search', 'skill_get', 'skill_create', 'skill_update',
            'skill_group_list', 'skill_group_get', 'skill_group_create', 'skill_group_update',
            'skill_attach', 'skill_group_assign',
            'path_list', 'path_get', 'path_create', 'path_update', 'path_delete',
            'call_options', 'conversation_list',
            'appointment_list', 'appointment_get', 'appointment_create', 'appointment_update', 'appointment_delete',
            'meeting_list', 'meeting_get', 'meeting_create', 'meeting_update', 'meeting_agenda_add', 'meeting_member_add',
            'survey_list', 'survey_get', 'survey_create', 'survey_update',
            'survey_question_create', 'survey_question_update', 'survey_question_delete', 'survey_question_order_update',
            'survey_campaign_list', 'survey_campaign_create', 'survey_campaign_get', 'survey_campaign_update',
            'survey_campaign_contacts_get', 'survey_campaign_contacts_add', 'survey_campaign_contact_remove',
            'survey_user_contacts_list', 'survey_user_contacts_search', 'survey_user_contacts_create',
            'survey_oneshot_send', 'survey_campaign_start', 'survey_results_get',
            'document_list', 'document_get', 'document_create', 'document_update', 'document_delete',
            'openai_generate_image', 'list_displays', 'get_display', 'update_display',
            'queue_list', 'queue_get', 'queue_create', 'queue_update',
            'project_list', 'project_get', 'project_create', 'project_update', 'project_task_create', 'project_task_update',
            'integration_list', 'integration_get', 'integration_create', 'integration_update',
            'remote_richbot_list', 'remote_richbot_get', 'remote_richbot_attach', 'remote_richbot_keyword_add',
            'playbook_list', 'playbook_get', 'playbook_create', 'playbook_update', 'playbook_steps_set',
            'tool_group_list', 'tool_group_get', 'tool_group_create', 'tool_group_update',
            'bare_server_status',
            'mcp_server_list', 'mcp_server_get', 'mcp_server_create', 'mcp_server_update', 'mcp_server_add_resource', 'mcp_server_prompt_set',
        ];
    }

    private function skillGroup(User $user, string $name, string $description): SkillGroup
    {
        return SkillGroup::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => $name],
            ['description' => $description]
        );
    }

    private function skill(User $user, string $name, string $summary, string $body, SkillGroup $group): void
    {
        $skill = Skill::query()->where('user_id', $user->id)->where('name', $name)->first();
        if (! $skill) {
            $skill = Skill::create([
                'user_id' => $user->id,
                'name' => $name,
                'slug' => Str::slug($name) ?: 'skill',
                'summary' => $summary,
                'body' => $body,
                'status' => 'active',
            ]);
        } else {
            $skill->summary = $summary;
            $skill->body = $body;
            $skill->status = 'active';
            $skill->save();
        }
        $group->skills()->syncWithoutDetaching([$skill->id]);
    }
}
