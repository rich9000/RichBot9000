<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { useSessionStore } from '../stores/session';

const session = useSessionStore();
const route = useRoute();
const router = useRouter();
const copied = ref('');
const previousTitle = typeof document !== 'undefined' ? document.title : '';

const tabs = [
    { id: 'overview', label: 'Overview' },
    { id: 'business', label: 'Business' },
    { id: 'cases', label: 'Try this' },
    { id: 'tasks', label: 'AI tasks' },
    { id: 'departments', label: 'Where to go' },
];

const tab = computed({
    get() {
        const q = route.query.tab;
        if (typeof q === 'string' && tabs.some((item) => item.id === q)) {
            return q;
        }
        return 'overview';
    },
    set(id) {
        const query = { ...route.query };
        if (id === 'overview') {
            delete query.tab;
        } else {
            query.tab = id;
        }
        router.replace({ query });
    },
});

onMounted(() => {
    document.title = 'How it works | RichBot 9000';
});

onUnmounted(() => {
    document.title = previousTitle || 'RichBot 9000';
});

function goTab(id) {
    tab.value = id;
}

async function copyPrompt(text) {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = text;
        window.setTimeout(() => {
            if (copied.value === text) {
                copied.value = '';
            }
        }, 1600);
    } catch {
        /* ignore */
    }
}

const startHere = [
    {
        tag: 'Office',
        title: 'Run the front desk',
        body: 'Contacts, appointments, SMS, and an after-hours number that books or takes a message.',
        tab: 'business',
    },
    {
        tag: 'Outreach',
        title: 'Ask people, then follow up',
        body: 'Surveys by email, SMS, or call. Named lists only. Nothing leaves until you Approve.',
        tab: 'business',
    },
    {
        tag: 'Ops',
        title: 'Keep the machine on a clock',
        body: 'CronBots, an inbox queue, lobby displays, and devices that check in.',
        tab: 'business',
    },
];

const overviewSteps = [
    {
        n: '01',
        title: 'Sign in and open chat',
        body: 'Work starts in Assistant Chat. That page is the full desk, so it has no Easy mode button. On a work page, Easy mode in the top bar is the assistant for the screen you already have open.',
    },
    {
        n: '02',
        title: 'Talk to Site Manager',
        body: 'Site Manager is the front desk. It greets, clarifies, then either starts a job or routes you to a department. It does not do Surveys or Appointments work itself.',
    },
    {
        n: '03',
        title: 'Departments use your tools',
        body: 'Each department is an assistant with a prompt and tools. Tools run as you. Tool groups decide what you may attach. My Tools is your inventory.',
    },
    {
        n: '04',
        title: 'Approve anything that leaves',
        body: 'Email, SMS, and calls wait in the same chat (or on Approvals). Cron, Queue, and jobs do not skip that leash.',
    },
    {
        n: '05',
        title: 'Open the records it touched',
        body: 'Contacts, surveys, appointments, meetings, documents, displays. Supervision is looking at those pages, not trusting a transcript.',
    },
];

const sitePieces = [
    {
        tag: 'Front desk',
        title: 'Site Manager',
        body: 'Routes you, lists departments, opens pages, and starts jobs. After a handoff it tells you who took over.',
    },
    {
        tag: 'Workers',
        title: 'Assistants and tools',
        body: 'An assistant is a system prompt, a model, and tools. The catalog is admin. You attach what your tool groups allow.',
    },
    {
        tag: 'Human leash',
        title: 'Approvals',
        body: 'A tool marked for approval waits. Approve in chat or on Approvals. Reject stops that send.',
    },
    {
        tag: 'Clock',
        title: 'CronBots',
        body: 'Run an assistant, a conversation path, or one tool later. New bots stay paused until you enable them. You still approve sends.',
    },
    {
        tag: 'Inbox',
        title: 'My Queue',
        body: 'Watch a mailbox or a webhook URL. Each inbound payload walks an ordered list of assistants. It does not auto-reply unless a step has send_email.',
    },
    {
        tag: 'Voice',
        title: 'Calls, SMS, paths',
        body: 'Inbound and outbound on Twilio. A conversation path is the phone tree: how a caller arrived, not the work plan.',
    },
    {
        tag: 'Screens',
        title: 'Live displays',
        body: 'A kiosk the assistant can draw on. Open the display link on a TV or tablet. Easy mode on Displays can push HTML. It will not invent numbers you have not collected.',
    },
    {
        tag: 'On the page',
        title: 'Easy mode',
        body: 'The top-bar button on a work page. It stays on that screen: surveys, skills, displays, playbooks, phone numbers, the path you have open, and the other records. Assistant Chat does not have it. Neither do Usage, Signal, this page, or the fullscreen screens (teleprompter, kiosk, meeting join, survey take).',
    },
    {
        tag: 'Margin',
        title: 'Page notes',
        body: 'Open the account menu. Under System, the note icon shows how many open notes are on this page. Click it to add one. The full list is Page notes.',
    },
    {
        tag: 'Devices',
        title: 'Remote Richbots',
        body: 'Paired devices check in, poll for commands, and send media home.',
    },
];

const glossary = [
    { term: 'Assistant', meaning: 'A system prompt, a model, and tools. Departments are assistants.' },
    { term: 'Tool', meaning: 'A function the model can call: create a survey, send SMS, book a slot.' },
    { term: 'Site Manager', meaning: 'The front-desk orchestrator. It starts jobs. It does not do department work.' },
    { term: 'Job', meaning: 'A checklist on one conversation. Site Manager starts it. Departments execute the steps.' },
    { term: 'Playbook', meaning: 'A named recipe an admin writes. Site Manager runs it. Not a phone tree.' },
    { term: 'Conversation path', meaning: 'A node graph for how a call or chat arrived. Not a playbook.' },
    { term: 'Approval', meaning: 'A human click before email, SMS, or a call actually leaves.' },
    { term: 'CronBot', meaning: 'A scheduled run of an assistant, path, or tool.' },
    { term: 'Queue', meaning: 'A mailbox or webhook worker. New mail or POSTs walk a chain of assistants. Silence is the default.' },
    { term: 'Project task', meaning: 'Work on Projects. Not the same as an AI job checklist.' },
    { term: 'Easy mode', meaning: 'The assistant for the work page you have open. Not a second chat on Assistant Chat.' },
];

const jobSteps = [
    {
        n: '01',
        title: 'You ask in chat',
        body: 'Say the outcome: who, what, and how it should leave. Site Manager calls job_create instead of doing the department work.',
    },
    {
        n: '02',
        title: 'A job starts from a playbook',
        body: 'It matches a recipe (or one freeform step). A checklist appears on the conversation. Playbooks are recipes. Conversation paths are how someone arrived.',
    },
    {
        n: '03',
        title: 'Departments do the steps',
        body: 'Same conversation. History stays. The acting assistant changes. Nested turns continue in the same stream, one at a time.',
    },
    {
        n: '04',
        title: 'You approve the send',
        body: 'Email, SMS, and calls wait in the same chat. Nothing auto-sends because a job is running. After Approve, the job continues.',
    },
    {
        n: '05',
        title: 'Gates pause for you',
        body: 'Missing phone? The job waits, Site Manager asks, you answer, it continues. Cancel anytime from the checklist.',
    },
];

const departments = [
    {
        group: 'Start here',
        items: [
            { name: 'Assistant Chat', path: '/chat', body: 'Site Manager, jobs, and approvals in the thread.', when: 'You want work done.' },
            { name: 'Approvals', path: '/approvals', body: 'The queue of tools waiting for a human.', when: 'A send is sitting there.' },
            { name: 'Call', path: '/bare-call', body: 'In-browser and phone voice.', when: 'You need to talk, not type.' },
            { name: 'Live display', path: '/displays', body: 'A kiosk the assistant can draw on.', when: 'A TV or tablet should show live HTML.' },
        ],
    },
    {
        group: 'The machine',
        items: [
            { name: 'My Assistants', path: '/assistants', body: 'Prompts, models, tools you own.', when: 'You want a specialist, not the front desk.' },
            { name: 'My Tools', path: '/tools', body: 'Functions this account can attach.', when: 'You need to see what an assistant is allowed to do.' },
            { name: 'My Queue', path: '/queues', body: 'Mailbox or webhook worker. No auto-reply by default.', when: 'Inbound mail or POSTs should become work, not a black hole.' },
            { name: 'CronBots', path: '/cronbots', body: 'Run an assistant later.', when: 'The same pulse should happen every Monday.' },
            { name: 'Skills', path: '/skills', body: 'Instruction sheets an assistant can follow. Easy mode can search or write one.', when: 'The same how-to should be reusable.' },
            { name: 'MCP servers', path: '/mcp-servers', body: 'Expose an orchestrator or assistants as MCP tools, prompts, and docs.', when: 'An outside agent should knock.' },
            { name: 'Remote Richbots', path: '/remote-richbots', body: 'Devices that check in.', when: 'A kiosk or field tablet is an agent.' },
        ],
    },
    {
        group: 'Records',
        items: [
            { name: 'Contacts', path: '/contacts', body: 'People the tools actually reach. You name them.', when: 'Outreach needs a short list, not the whole directory.' },
            { name: 'Surveys', path: '/surveys', body: 'Questions, campaigns, results.', when: 'You need answers by web, SMS, or call.' },
            { name: 'Appointments', path: '/appointments', body: 'Slots and reminders.', when: 'Someone asked for a time.' },
            { name: 'Meetings', path: '/meetings', body: 'Rooms, invites, takeaways.', when: 'The standup should leave minutes.' },
            { name: 'Projects', path: '/projects', body: 'Work that is not a job checklist.', when: 'Humans own the tasks.' },
            { name: 'Documents', path: '/documents', body: 'Files assistants can read.', when: 'The model should use a spec or a live tool output.' },
            { name: 'Page notes', path: '/page-notes', body: 'Notes left on a page. Add one from the account menu, under System.', when: 'This screen needs a reminder the whole workspace can see.' },
        ],
    },
    {
        group: 'Admin',
        items: [
            { name: 'Playbooks', path: '/admin/playbooks', body: 'Author recipes. Site Manager runs them.', when: 'The same multi-step job should happen again.' },
            { name: 'Orchestrators', path: '/admin/orchestrators', body: 'Primary assistant and department roster.', when: 'You are changing who sits at the front desk.' },
            { name: 'Conversation Paths', path: '/admin/paths', body: 'Voice and chat graphs. This catalog is under Admin. Your own paths stay under Calls & Meetings.', when: 'A DID needs a path, not a free chat.' },
            { name: 'Phone numbers', path: '/admin/phone-numbers', body: 'Twilio and SIP lines. The form creates the line. Easy mode can check Twilio or point a path at a number.', when: 'A saved line should answer, or you need to see which path owns a DID.' },
            { name: 'Catalog Tools', path: '/admin/tools', body: 'The global tool list.', when: 'A new function should exist for everyone.' },
        ],
    },
];

const businessCases = [
    {
        tag: 'Front desk',
        title: 'A number that never closes',
        body: 'Point a Twilio number at a conversation path. After hours it answers, books, or takes a message. Chat cannot wire the DID. Open Conversation Paths under Admin, or Phone numbers if the line is already saved. Call is for an outbound test.',
        uses: ['Paths', 'Voice', 'Appointments'],
        path: '/admin/paths',
        where: 'page',
        say: 'Make a path named After-hours',
    },
    {
        tag: 'Outreach',
        title: 'Campaigns with a leash',
        body: 'The only seeded job recipe is survey_send. Site Manager starts it. Surveys builds the form. You still Approve email, SMS, and the call. Needs a real email; a call also needs a phone or it will ask.',
        uses: ['Surveys', 'Contacts', 'Approvals', 'Jobs'],
        path: '/chat',
        where: 'chat',
        say: 'Send Ethan at ethan@example.com a dinner survey by email, then call him at +15555550100.',
    },
    {
        tag: 'Support',
        title: 'An inbox that triages',
        body: 'My Queue walks a mailbox or webhook through assistants. It does not start an AI job, and it does not auto-reply unless a step has send_email. Email needs a managed mailbox and password; webhook gives you a POST URL.',
        uses: ['Queue', 'Assistants'],
        path: '/queues',
        where: 'page',
        say: 'Watch info@richbot9000.com and triage new mail',
    },
    {
        tag: 'Ops',
        title: 'Work humans forget',
        body: 'CronBots run an assistant, a path, or one tool later. There is no “weekly pulse” playbook unless you write one. New bots stay paused until you enable them.',
        uses: ['CronBots'],
        path: '/cronbots',
        where: 'page',
        say: 'Every Monday at 9, schedule survey_list',
    },
    {
        tag: 'Venue',
        title: 'Lobby TV and field eyes',
        body: 'Easy mode on Displays can push HTML to a kiosk. It will not invent survey totals you have not collected. Remote devices are a different page.',
        uses: ['Displays'],
        path: '/displays',
        where: 'page',
        say: 'Show a dinner checklist with big type',
    },
    {
        tag: 'Teams',
        title: 'Meetings that leave a trail',
        body: 'Site Manager routes to Meetings. meeting_create makes the room and join link. Minutes and action items are later, on that meeting.',
        uses: ['Meetings'],
        path: '/meetings',
        where: 'chat',
        say: 'Start a meeting called Friday standup and give me a join link.',
    },
    {
        tag: 'Small team',
        title: 'CRM without a CRM',
        body: 'One department per turn. Add the contact, then book the slot as a second ask — or do both on the Contacts / Appointments pages.',
        uses: ['Contacts', 'Appointments'],
        path: '/contacts',
        where: 'chat',
        say: 'Add Sam Dinner at sam@example.com to a group named VIP.',
    },
    {
        tag: 'Help desk',
        title: 'Domain tools on the same desk',
        body: 'Rainbow (or any Integration) only works if that assistant actually has those tools. Site Manager does not look up accounts by default. No copyable line until the tools are attached.',
        uses: ['Integrations'],
        path: '/integrations',
    },
    {
        tag: 'Playbooks',
        title: 'Multi-step work without a mega-prompt',
        body: 'Admins author playbooks. Site Manager runs them. Clone is Easy mode on Playbooks, not a chat job. Regular users cannot write the catalog.',
        uses: ['Playbooks', 'Jobs'],
        path: '/admin/playbooks',
        where: 'page',
        say: 'Clone the survey send recipe for reminders',
    },
    {
        tag: 'IT',
        title: 'Automation you can say yes to',
        body: 'Approvals is a real list. Tool groups, MCP, and live documents are setup, not a one-line job.',
        uses: ['Approvals'],
        path: '/approvals',
        where: 'chat',
        say: 'What is waiting for me to approve?',
    },
];

const roles = [
    { who: 'Owner / office', runs: 'Contacts, appointments, SMS, after-hours path' },
    { who: 'Marketing / CS', runs: 'Surveys, campaigns, the approval queue' },
    { who: 'Ops', runs: 'CronBots, email and webhook queues, displays, remote devices' },
    { who: 'Admin', runs: 'Assistants, tool groups, playbooks, Twilio, mail' },
    { who: 'Everyone', runs: 'Assistant Chat, or Easy mode on a work page. Chat has no Easy mode button.' },
];

const cases = [
    {
        tag: 'Flagship',
        title: 'Dinner survey, then a call',
        body: 'This is the seeded survey_send job. Put an email in the line. If you also want a call and omit the number, Site Manager asks — that is the gate, not a separate prompt.',
        say: 'Send Ethan at ethan@example.com a dinner survey by email, then call him at +15555550100.',
    },
    {
        tag: 'Named people only',
        title: 'Feedback from a short list',
        body: 'Same recipe. Names without addresses get you a clarifying question, not a send. Never the whole directory.',
        say: 'Email Maya at maya@example.com, Luis at luis@example.com, and Priya at priya@example.com these three questions: what should we eat, what time, and who is bringing dessert.',
    },
    {
        tag: 'Appointments',
        title: 'Book the Friday slot',
        body: 'Site Manager routes to Appointments. It does not start survey_send. Naive times are America/Chicago.',
        say: 'Book 30 minutes with Dana on Friday afternoon.',
    },
    {
        tag: 'Meetings',
        title: 'Room and join link',
        body: 'Routes to Meetings. Creates the room. Agenda, recording, and takeaways are later on that meeting.',
        say: 'Start a meeting called Friday standup and give me a join link.',
    },
    {
        tag: 'Contacts',
        title: 'Add a person to a group',
        body: 'Routes to Contacts. One department. Book lunch as a second message, or open Appointments.',
        say: 'Add Sam Dinner at sam@example.com to a group named VIP.',
    },
    {
        tag: 'Approvals',
        title: 'See the leash',
        body: 'Routes to Approvals and lists the queue. Does not approve anything until you say so.',
        say: 'What is waiting for me to approve?',
    },
];
</script>

<template>
    <article class="rb-how">
        <header v-if="!session.isLoggedIn" class="rb-how-public-bar">
            <a href="/" class="rb-how-brand">RichBot 9000</a>
            <div class="rb-how-public-links">
                <a href="/">Home</a>
                <RouterLink to="/login">Sign in</RouterLink>
                <RouterLink to="/register">Create an account</RouterLink>
            </div>
        </header>

        <p class="rb-how-kicker">Assistants with tools. A front desk. You still approve the send.</p>
        <h1>How it works</h1>
        <p class="rb-how-lead">
            RichBot 9000 is an ops desk: chat, voice, SMS, scheduled bots, a mailbox worker, and records those tools can touch.
            Give an assistant hands, a phone number, a schedule, and a human Approve button. Site Manager is the front desk. Departments do the work.
        </p>
        <div class="rb-how-actions">
            <RouterLink v-if="session.isLoggedIn" class="rb-btn" to="/chat">Open chat</RouterLink>
            <template v-else>
                <RouterLink class="rb-btn" to="/login">Sign in</RouterLink>
                <RouterLink class="rb-btn ghost" to="/register">Create an account</RouterLink>
            </template>
            <a class="rb-btn ghost" href="/download">Get the Android app</a>
        </div>

        <div class="rb-how-tabs" role="tablist" aria-label="How it works">
            <button
                v-for="item in tabs"
                :key="item.id"
                class="rb-tab"
                :class="{ on: tab === item.id }"
                type="button"
                role="tab"
                :aria-selected="tab === item.id"
                @click="tab = item.id"
            >{{ item.label }}</button>
        </div>

        <div v-if="tab === 'overview'" role="tabpanel">
            <section class="rb-how-section" style="margin-top:0">
                <h2>Start here</h2>
                <p class="rb-muted">Pick the job you actually have. Business is who it is for. Try this is what to type in chat.</p>
                <div class="rb-how-cases">
                    <article v-for="item in startHere" :key="item.title" class="rb-how-case">
                        <span class="rb-how-tag">{{ item.tag }}</span>
                        <h3>{{ item.title }}</h3>
                        <p>{{ item.body }}</p>
                        <p class="rb-how-say">
                            <button type="button" class="rb-btn sm ghost" @click="goTab(item.tab)">See business uses</button>
                        </p>
                    </article>
                </div>
            </section>
            <section class="rb-how-section">
                <h2>The site, in one loop</h2>
                <ol class="rb-how-steps">
                    <li v-for="step in overviewSteps" :key="step.n">
                        <span class="rb-how-n">{{ step.n }}</span>
                        <div>
                            <h3>{{ step.title }}</h3>
                            <p>{{ step.body }}</p>
                        </div>
                    </li>
                </ol>
            </section>
            <section class="rb-how-section">
                <h2>What the machine is made of</h2>
                <div class="rb-how-cases">
                    <article v-for="item in sitePieces" :key="item.title" class="rb-how-case">
                        <span class="rb-how-tag">{{ item.tag }}</span>
                        <h3>{{ item.title }}</h3>
                        <p>{{ item.body }}</p>
                    </article>
                </div>
            </section>
            <section class="rb-how-section">
                <h2>Names that are easy to mix up</h2>
                <div class="rb-how-table-wrap">
                    <table class="rb-table rb-how-glossary">
                        <tbody>
                            <tr v-for="row in glossary" :key="row.term">
                                <th>{{ row.term }}</th>
                                <td>{{ row.meaning }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <div v-else-if="tab === 'business'" role="tabpanel">
            <section class="rb-how-section" style="margin-top:0">
                <h2>What a business uses it for</h2>
                <p class="rb-muted">
                    Jobs the platform already has hands for. A copy line is only here if Site Manager or Easy mode on that page can run it.
                    Chat is Site Manager. “On this page” means paste in Easy mode after you open it. Named people need an email or phone. Sends still wait for Approve.
                </p>
                <div class="rb-how-cases">
                    <article v-for="item in businessCases" :key="item.title" class="rb-how-case">
                        <span class="rb-how-tag">{{ item.tag }}</span>
                        <h3>{{ item.title }}</h3>
                        <p>{{ item.body }}</p>
                        <p class="rb-how-uses">
                            <span v-for="piece in item.uses" :key="piece">{{ piece }}</span>
                        </p>
                        <p v-if="item.say" class="rb-how-say">
                            <span>{{ item.where === 'page' ? 'On this page' : 'Chat' }}</span>
                            “{{ item.say }}”
                            <button type="button" class="rb-btn sm ghost" @click="copyPrompt(item.say)">
                                {{ copied === item.say ? 'Copied' : 'Copy' }}
                            </button>
                            <RouterLink v-if="session.isLoggedIn && item.path" class="rb-btn sm ghost" :to="item.path">Open</RouterLink>
                        </p>
                        <p v-else-if="session.isLoggedIn && item.path" class="rb-how-say">
                            <RouterLink class="rb-btn sm ghost" :to="item.path">Open</RouterLink>
                        </p>
                    </article>
                </div>
            </section>
            <section class="rb-how-section">
                <h2>Who runs what</h2>
                <div class="rb-how-table-wrap">
                    <table class="rb-table rb-how-glossary">
                        <thead>
                            <tr>
                                <th>Role</th>
                                <th>What they actually run</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in roles" :key="row.who">
                                <th>{{ row.who }}</th>
                                <td>{{ row.runs }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <div v-else-if="tab === 'tasks'" role="tabpanel">
            <section class="rb-how-section" style="margin-top:0">
                <h2>AI tasks</h2>
                <p class="rb-muted">
                    Use a job when the work spans more than one department or needs a checklist you can cancel.
                    For a single page (edit this survey, book this slot), stay in Easy mode on that page.
                    Authoring lives on Playbooks. Running lives in chat.
                </p>
                <ol class="rb-how-steps">
                    <li v-for="step in jobSteps" :key="step.n">
                        <span class="rb-how-n">{{ step.n }}</span>
                        <div>
                            <h3>{{ step.title }}</h3>
                            <p>{{ step.body }}</p>
                        </div>
                    </li>
                </ol>
            </section>
            <section class="rb-how-section">
                <h2>What a step can be</h2>
                <ul class="rb-how-limits">
                    <li><strong>do</strong> — one department does the work, then marks the step done.</li>
                    <li><strong>wave</strong> — same as do, grouped with siblings. Finish the wave before the next. Still one turn at a time.</li>
                    <li><strong>gate</strong> — pause, ask you, continue when Site Manager marks it done.</li>
                    <li><strong>join</strong> — auto-completes when earlier waves are finished. No assistant talks.</li>
                </ul>
            </section>
            <section class="rb-how-section">
                <h2>What it will not do</h2>
                <ul class="rb-how-limits">
                    <li>It will not email, text, or call without your Approve.</li>
                    <li>It will not blast the whole contact directory. You name the people.</li>
                    <li>A wave is a stage, not two assistants talking at once.</li>
                    <li>Playbooks are recipes. Conversation paths are how a call or chat arrived. Project tasks are a different list.</li>
                </ul>
            </section>
        </div>

        <div v-else-if="tab === 'departments'" role="tabpanel">
            <section class="rb-how-section" style="margin-top:0">
                <h2>Where to go</h2>
                <p class="rb-muted">
                    Site Manager routes here. Each row is an assistant with a default page.
                    The side menu is Today, People, Calls & Meetings, Content, Automation, and Admin.
                    This page is on Home and the sign-in screen. Public visitors see the path.
                </p>
                <div v-for="block in departments" :key="block.group" class="rb-how-dept">
                    <h3>{{ block.group }}</h3>
                    <div class="rb-how-cases">
                        <article v-for="item in block.items" :key="item.path" class="rb-how-case">
                            <h3>
                                <RouterLink v-if="session.isLoggedIn" :to="item.path">{{ item.name }}</RouterLink>
                                <span v-else>{{ item.name }}</span>
                            </h3>
                            <p>{{ item.body }}</p>
                            <p class="rb-how-say"><span>Open when</span> {{ item.when }}</p>
                            <p class="rb-how-say"><span>Path</span> {{ item.path }}</p>
                        </article>
                    </div>
                </div>
            </section>
        </div>

        <div v-else role="tabpanel">
            <section class="rb-how-section" style="margin-top:0">
                <h2>What to type in chat</h2>
                <p class="rb-muted">
                    Paste into Assistant Chat after you sign in. Site Manager either starts survey_send or routes to one department.
                    Names need an email or phone in the line. Approve still stops the send.
                    For jobs that live on another page, see
                    <button type="button" class="rb-how-inline" @click="goTab('business')">Business</button>.
                </p>
                <div class="rb-how-cases">
                    <article v-for="item in cases" :key="item.title" class="rb-how-case">
                        <span class="rb-how-tag">{{ item.tag }}</span>
                        <h3>{{ item.title }}</h3>
                        <p>{{ item.body }}</p>
                        <p class="rb-how-say">
                            <span>Chat</span>
                            “{{ item.say }}”
                            <button type="button" class="rb-btn sm ghost" @click="copyPrompt(item.say)">
                                {{ copied === item.say ? 'Copied' : 'Copy' }}
                            </button>
                        </p>
                    </article>
                </div>
            </section>
        </div>
    </article>
</template>
