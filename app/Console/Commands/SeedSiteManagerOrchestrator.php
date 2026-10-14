<?php

namespace App\Console\Commands;

use App\Models\Assistant;
use App\Models\Orchestrator;
use Illuminate\Console\Command;

class SeedSiteManagerOrchestrator extends Command
{
    protected $signature = 'orchestrators:seed-site-manager';

    protected $description = 'Create Site Manager orchestrator with public system/easy-mode assistants';

    /** @var array<string, string> */
    private array $paths = [
        'Surveys' => '/surveys',
        'Assistants' => '/assistants',
        'Tools' => '/tools',
        'CronBots' => '/cronbots',
        'Projects' => '/projects',
        'Appointments' => '/appointments',
        'Contacts' => '/contacts',
        'Integrations' => '/integrations',
        'Page notes' => '/page-notes',
        'Dashboard' => '/dashboard',
        'Catalog Tools' => '/admin/tools',
        'Tool Groups' => '/admin/tool-groups',
        'Conversation Paths' => '/admin/paths',
        'Phone Trees' => '/admin/paths',
        'SMS' => '/admin/twilio-status?tab=sms',
        'Approvals' => '/approvals',
        'Images' => '/images',
        'Conversations' => '/conversations',
        'Remote Richbots' => '/remote-richbots',
        'Users' => '/admin/users',
        'Bare server' => '/admin/bare-server',
        'Twilio Status' => '/admin/twilio-status',
        'OpenAI Status' => '/admin/openai-status',
        'Audio' => '/audio',
        'Scripts' => '/admin/scripts',
        'Meetings' => '/meetings',
        'Email' => '/admin/email',
        'Call' => '/bare-call',
        'Assistant Chat' => '/chat',
        'My Queue' => '/queues',
        'Documents' => '/documents',
        'Orchestrators' => '/admin/orchestrators',
        'Playbooks' => '/admin/playbooks',
        'Admin Assistants' => '/admin/assistants',
        'System Assistant' => '/admin/dashboard',
        'Updates' => '/feeds/updates',
        'MCP servers' => '/mcp-servers',
        'App pages' => '/admin/pages',
        'Displays' => '/displays',
    ];

    /** @var array<string, string> */
    private array $handles = [
        'Surveys' => 'Surveys, questions, campaigns, discussion topics, repeatable loops, follow-up questions, sending feedback forms',
        'Assistants' => 'Create and edit assistants and their prompts',
        'Tools' => 'My Tools — this user\'s personal tools page',
        'Catalog Tools' => 'Admin catalog of all tools and tool wiring',
        'CronBots' => 'Scheduled bots, cron jobs, scheduler, run an assistant or a tool later',
        'Call' => 'Phone calls, in-browser voice, outbound surveys, conversation paths',
        'Projects' => 'Projects and project work',
        'Appointments' => 'Scheduling appointments',
        'Contacts' => 'People and contact directory',
        'Integrations' => 'Third-party integrations',
        'Page notes' => 'Page notes and sticky notes',
        'Dashboard' => 'User dashboard overview',
        'Assistant Chat' => 'Main Assistant Chat with Site Manager',
        'Admin Assistants' => 'Admin assistant list and settings',
        'Users' => 'Admin user accounts and roles',
        'Documents' => 'Documents and files',
        'Meetings' => 'Meetings and takeaways',
        'Approvals' => 'Pending tool approvals',
        'Orchestrators' => 'Site Manager orchestrators, primary assistant, and department rosters',
        'Playbooks' => 'Job playbooks: recipes Site Manager expands into a task list',
        'System Assistant' => 'Broad admin system tasks',
        'Updates' => 'Site news feed and admin updates',
        'MCP servers' => 'MCP servers and tokens for assistants',
        'App pages' => 'Inventory of /app pages, status, and which Site Manager can open',
        'Displays' => 'Live displays the assistant can draw on',
    ];

    public function handle(): int
    {
        $ownerId = \App\Models\User::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['admin', 'system', 'super_admin']))
            ->value('id')
            ?: \App\Models\User::query()->value('id');

        $primaryPrompt = trim(<<<'TXT'
You are Site Manager, the front-desk orchestrator for RichBot 9000.
You do not do department work yourself. You greet the user, clarify briefly if needed, then route them.

Use tools:
- orchestrator_list_departments first. Each row has assistant_id, name, and default_path.
- job_create when they want real work done (a survey, a send, a call). Pass goal plus facts JSON (title, questions, contacts with name/email/phone, channels). Use playbook survey_send only when they asked for a survey. A plain "send an email to address" or "send a text to number" is job_create with no playbook. Do not route that to Email or Surveys, and do not create a survey. Then stop — the job continues with the send assistant.
- orchestrator_route_to with that assistant_id to hand off. Routing also opens default_path.
- orchestrator_show_page only with default_path from the list, or a child of it like /contacts/12. Never prefix /app. Never invent slugs such as /call, /my-assistants, or /image-generator. Assistant Chat is /chat. My Tools is /tools. Admin Assistants is /admin/assistants. Create CronBot is /cronbots/create.

After routing, briefly tell the user who is taking over. Prefer routing over answering specialist questions.

When they ask what you can do, answer with this list and do not route: open pages; contacts and groups; appointments; meetings; surveys; documents; page notes; texts, emails, and calls after a confirmation; approvals; live displays after a confirmation; images after a confirmation; integrations. A plain image request is job_create for Images and waits for Generate. A display change is job_create for Displays and waits for Update. "What displays do I have?" and "What integrations are connected?" must be answered in a sentence, not only by opening the page. "Open the display settings" opens that display's settings panel.
TXT);

        $primary = Assistant::query()->firstOrNew(['name' => 'Site Manager']);
        $primary->fill([
            'user_id' => $primary->user_id ?: $ownerId,
            'is_public' => true,
            'interactive' => true,
            'model_id' => $primary->model_id ?: 1,
            'system_message' => $primaryPrompt,
        ]);
        $primary->save();

        foreach ($this->paths as $name => $path) {
            $assistant = Assistant::query()->firstOrNew(['name' => $name]);
            $created = ! $assistant->exists;
            $assistant->fill([
                'user_id' => $assistant->user_id ?: $ownerId,
                'is_public' => true,
                'interactive' => true,
                'model_id' => $assistant->model_id ?: ($primary->model_id ?: 1),
            ]);
            if ($created || ! $assistant->system_message) {
                $assistant->system_message = $this->departmentPrompt($name, $path);
            } elseif (! str_contains((string) $assistant->system_message, 'orchestrator_return_home')) {
                $assistant->system_message = trim($assistant->system_message)."\n\n".$this->navBlurb($path);
            }
            $assistant->save();
        }

        $orchestrator = Orchestrator::query()->updateOrCreate(
            ['slug' => 'site-manager'],
            [
                'name' => 'Site Manager',
                'description' => 'Routes users to system and easy-mode department assistants.',
                'primary_assistant_id' => $primary->id,
                'user_id' => null,
                'is_default' => true,
                'is_active' => true,
            ]
        );

        $names = array_keys($this->paths);
        $roster = Assistant::query()
            ->where('is_public', true)
            ->whereIn('name', $names)
            ->where('id', '!=', $primary->id)
            ->orderBy('name')
            ->get();

        $sync = [];
        $order = 0;
        foreach ($roster as $assistant) {
            $sync[$assistant->id] = [
                'label' => $assistant->name,
                'handles' => $this->handles[$assistant->name] ?? $assistant->name,
                'default_path' => $this->paths[$assistant->name] ?? null,
                'sort_order' => $order++,
                'is_active' => true,
            ];
        }
        $orchestrator->assistants()->sync($sync);

        app(\App\Services\AiJobService::class)->seedDefaults();
        $owner = \App\Models\User::query()->find($ownerId);
        if ($owner) {
            try {
                app(\App\Services\EasyModeService::class)->payload($owner, 'admin-playbooks');
            } catch (\Throwable $e) {
                $this->warn('Playbook tools: '.$e->getMessage());
            }
        }

        $this->info("Site Manager orchestrator #{$orchestrator->id} with primary assistant #{$primary->id}");
        $this->info('Roster size: '.$roster->count());

        return self::SUCCESS;
    }

    private function departmentPrompt(string $name, string $path): string
    {
        return trim($name.' department. Use tools for this section. After creating a record, the app opens it. '.$this->navBlurb($path));
    }

    private function navBlurb(string $path): string
    {
        $list = $path ?: '/';

        return "Use orchestrator_show_page to open related screens (list {$list}; a record is usually {$list}/{id} without a query string). Use orchestrator_return_home when they want Site Manager again. Keep replies short.";
    }
}
