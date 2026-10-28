import { createRouter, createWebHistory } from 'vue-router';
import { spaPath } from './format';
import { rememberMobileFromRoute } from './mobileApp';
import { useSessionStore } from './stores/session';
import { placeholderRoutes } from './nav';

const routes = [
    { path: '/login', name: 'login', component: () => import('./pages/Login.vue') },
    { path: '/register', name: 'register', component: () => import('./pages/Register.vue') },
    { path: '/how-it-works', name: 'how-it-works', component: () => import('./pages/HowItWorks.vue') },
    { path: '/blackjack-test', redirect: '/' },
    { path: '/verify', name: 'verify', component: () => import('./pages/Verify.vue'), meta: { auth: true } },
    { path: '/verify-email/:token', name: 'verify-email', component: () => import('./pages/VerifyEmail.vue') },
    { path: '/', name: 'home', component: () => import('./pages/Home.vue'), meta: { auth: true } },
    { path: '/dashboard', name: 'dashboard', component: () => import('./pages/Dashboard.vue'), meta: { auth: true } },
    { path: '/admin/dashboard', name: 'admin-dashboard', component: () => import('./pages/AdminDashboard.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/pages', name: 'admin-pages', component: () => import('./pages/AdminPages.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/profile', name: 'profile', component: () => import('./pages/UserProfile.vue'), meta: { auth: true, dataPage: true } },
    { path: '/notifications', name: 'notifications', component: () => import('./pages/Notifications.vue'), meta: { auth: true } },
    { path: '/chat', name: 'chat', component: () => import('./pages/Chat.vue'), meta: { auth: true } },
    { path: '/mobile', name: 'mobile', component: () => import('./pages/Chat.vue'), meta: { auth: true, mobile: true } },
    { path: '/phone-call', redirect: '/bare-call' },
    { path: '/bare-call', name: 'bare-call', component: () => import('./pages/BareCall.vue'), meta: { auth: true, roles: ['user', 'assistant_phone_call_user'] } },
    { path: '/images', name: 'images', component: () => import('./pages/Images.vue'), meta: { auth: true, roles: ['user'] } },
    { path: '/displays/:id', name: 'display-show', component: () => import('./pages/Displays.vue'), meta: { auth: true } },
    { path: '/displays', name: 'displays', component: () => import('./pages/Displays.vue'), meta: { auth: true } },
    { path: '/teleprompter/remote', name: 'teleprompter-remote', component: () => import('./pages/TeleprompterRemote.vue'), meta: { auth: true, bare: true } },
    { path: '/teleprompter/:documentId', name: 'teleprompter-document', component: () => import('./pages/Teleprompter.vue'), meta: { auth: true, bare: true } },
    { path: '/teleprompter', name: 'teleprompter', component: () => import('./pages/Teleprompter.vue'), meta: { auth: true, bare: true } },
    { path: '/conversations', name: 'conversations', component: () => import('./pages/Conversations.vue'), meta: { auth: true } },
    { path: '/usage', name: 'usage', component: () => import('./pages/Usage.vue'), meta: { auth: true } },
    { path: '/approvals', name: 'approvals', component: () => import('./pages/Approvals.vue'), meta: { auth: true } },
    { path: '/updates', redirect: '/feeds/updates' },
    { path: '/feeds/:slug', name: 'feed', component: () => import('./pages/Feed.vue'), meta: { auth: true } },
    { path: '/contacts', name: 'contacts', component: () => import('./pages/Contacts.vue'), meta: { auth: true, roles: ['user'] } },
    { path: '/contacts/:id', name: 'contact-show', component: () => import('./pages/ContactShow.vue'), meta: { auth: true, roles: ['user'] } },
    { path: '/appointments', name: 'appointments', component: () => import('./pages/Appointments.vue'), meta: { auth: true, roles: ['user'] } },
    { path: '/appointments/:id', name: 'appointment-show', component: () => import('./pages/AppointmentShow.vue'), meta: { auth: true, roles: ['user'] } },
    { path: '/meetings', name: 'meetings', component: () => import('./pages/Meetings.vue'), meta: { auth: true, roles: ['user'] } },
    { path: '/meetings/:id', name: 'meeting-show', component: () => import('./pages/MeetingShow.vue'), meta: { auth: true, roles: ['user'] } },
    { path: '/m/:token', name: 'meeting-join', component: () => import('./pages/MeetingJoin.vue'), meta: { bare: true } },
    { path: '/surveys', name: 'surveys', component: () => import('./pages/Surveys.vue'), meta: { auth: true, roles: ['surveys_user'] } },
    { path: '/surveys/:id/campaigns/:campaignId', name: 'survey-campaign', component: () => import('./pages/SurveyCampaignShow.vue'), meta: { auth: true, roles: ['surveys_user'] } },
    { path: '/surveys/:id', name: 'survey-show', component: () => import('./pages/SurveyShow.vue'), meta: { auth: true, roles: ['surveys_user'] } },
    { path: '/s/:token', name: 'survey-take', component: () => import('./pages/SurveyTake.vue'), meta: { bare: true } },
    { path: '/projects', name: 'projects', component: () => import('./pages/Projects.vue'), meta: { auth: true, roles: ['user'] } },
    { path: '/projects/:id', name: 'project-show', component: () => import('./pages/ProjectShow.vue'), meta: { auth: true, roles: ['user'] } },
    { path: '/paths', name: 'paths', component: () => import('./pages/AdminConversationPaths.vue'), meta: { auth: true, roles: ['user'] } },
    { path: '/paths/:id', name: 'path-edit', component: () => import('./pages/AdminConversationPathEditor.vue'), meta: { auth: true, roles: ['user'], dataPage: true } },
    { path: '/skills', name: 'skills', component: () => import('./pages/Skills.vue'), meta: { auth: true } },
    { path: '/skills/:id', name: 'skill-show', component: () => import('./pages/SkillShow.vue'), meta: { auth: true } },
    { path: '/memories', name: 'memories', component: () => import('./pages/Memories.vue'), meta: { auth: true } },
    { path: '/page-notes', name: 'page-notes', component: () => import('./pages/PageNotes.vue'), meta: { auth: true } },
    { path: '/page-notes/:id', name: 'page-note-show', component: () => import('./pages/PageNoteShow.vue'), meta: { auth: true } },
    { path: '/assistants', name: 'assistants', component: () => import('./pages/Assistants.vue'), meta: { auth: true } },
    { path: '/assistants/:id', name: 'assistant-show', component: () => import('./pages/AssistantShow.vue'), meta: { auth: true } },
    { path: '/tools', name: 'tools', component: () => import('./pages/Tools.vue'), meta: { auth: true } },
    { path: '/tools/:id', name: 'tool-show', component: () => import('./pages/ToolShow.vue'), meta: { auth: true } },
    { path: '/mcp-servers', name: 'mcp-servers', component: () => import('./pages/McpServers.vue'), meta: { auth: true } },
    { path: '/mcp-servers/:id', name: 'mcp-server-show', component: () => import('./pages/McpServerShow.vue'), meta: { auth: true } },
    { path: '/mcp-oauth', name: 'mcp-oauth', component: () => import('./pages/McpOAuth.vue') },
    { path: '/admin/assistants', name: 'admin-assistants', component: () => import('./pages/AdminAssistants.vue'), meta: { auth: true, roles: ['admin', 'tools_admin'] } },
    { path: '/admin/orchestrators', name: 'admin-orchestrators', component: () => import('./pages/AdminOrchestrators.vue'), meta: { auth: true, roles: ['admin', 'user'] } },
    { path: '/admin/orchestrators/:id', name: 'admin-orchestrator-show', component: () => import('./pages/AdminOrchestratorShow.vue'), meta: { auth: true, roles: ['admin', 'user'], dataPage: true } },
    { path: '/admin/playbooks', name: 'admin-playbooks', component: () => import('./pages/AdminPlaybooks.vue'), meta: { auth: true, roles: ['admin', 'user'] } },
    { path: '/admin/playbooks/:id', name: 'admin-playbook-show', component: () => import('./pages/AdminPlaybookShow.vue'), meta: { auth: true, roles: ['admin', 'user'], dataPage: true } },
    { path: '/admin/skills', name: 'admin-skills', component: () => import('./pages/AdminSkills.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/tools', name: 'admin-tools', component: () => import('./pages/AdminTools.vue'), meta: { auth: true, roles: ['admin', 'tools_admin'] } },
    { path: '/admin/tool-groups', name: 'admin-tool-groups', component: () => import('./pages/AdminToolGroups.vue'), meta: { auth: true, roles: ['admin', 'tools_admin', 'user'] } },
    { path: '/admin/tool-groups/:id', name: 'admin-tool-group-show', component: () => import('./pages/AdminToolGroupShow.vue'), meta: { auth: true, roles: ['admin', 'tools_admin', 'user'] } },
    { path: '/admin/phone-trees', redirect: '/admin/paths' },
    { path: '/admin/phone-trees/:id', redirect: '/admin/paths' },
    { path: '/admin/sms', redirect: { path: '/admin/twilio-status', query: { tab: 'sms' } } },
    { path: '/admin/paths', name: 'admin-paths', component: () => import('./pages/AdminConversationPaths.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/paths/:id', name: 'admin-path-edit', component: () => import('./pages/AdminConversationPathEditor.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/section', redirect: '/admin/users' },
    { path: '/admin/users', name: 'admin-users', component: () => import('./pages/AdminUsers.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/users/:id', name: 'admin-user-show', component: () => import('./pages/UserProfile.vue'), meta: { auth: true, roles: ['admin'], dataPage: true } },
    { path: '/audio', name: 'audio', component: () => import('./pages/AdminAudio.vue'), meta: { auth: true } },
    { path: '/audio/:id', name: 'audio-show', component: () => import('./pages/AudioShow.vue'), meta: { auth: true } },
    { path: '/admin/audio', name: 'admin-audio', component: () => import('./pages/AdminAudio.vue'), meta: { auth: true, roles: ['admin'], admin: true } },
    { path: '/admin/audio/:id', name: 'admin-audio-show', component: () => import('./pages/AudioShow.vue'), meta: { auth: true, roles: ['admin'], admin: true } },
    { path: '/documents', name: 'documents', component: () => import('./pages/Documents.vue'), meta: { auth: true } },
    { path: '/documents/:id', name: 'document-show', component: () => import('./pages/DocumentShow.vue'), meta: { auth: true } },
    { path: '/admin/documents', name: 'admin-documents', component: () => import('./pages/Documents.vue'), meta: { auth: true, roles: ['admin'], admin: true } },
    { path: '/admin/documents/:id', name: 'admin-document-show', component: () => import('./pages/DocumentShow.vue'), meta: { auth: true, roles: ['admin'], admin: true } },
    { path: '/admin/scripts', name: 'admin-scripts', component: () => import('./pages/AdminScripts.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/scripts/:id', name: 'script-show', component: () => import('./pages/ScriptShow.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/bare-server', name: 'admin-bare', component: () => import('./pages/AdminBareServer.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/bare-dashboard', name: 'admin-bare-dash', component: () => import('./pages/AdminBareServer.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/phone-numbers', name: 'admin-phone-numbers', component: () => import('./pages/AdminPhoneNumbers.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/phone-numbers/:id', name: 'admin-phone-number', component: () => import('./pages/AdminPhoneNumberShow.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/twilio-status', name: 'admin-twilio', component: () => import('./pages/AdminTwilioStatus.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/openai-status', name: 'admin-openai', component: () => import('./pages/AdminOpenAiStatus.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/usage', name: 'admin-usage', component: () => import('./pages/AdminUsage.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/signal', name: 'admin-signal', component: () => import('./pages/AdminSignal.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/email', name: 'admin-email', component: () => import('./pages/AdminEmail.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/admin/queues', name: 'admin-queues', component: () => import('./pages/AdminQueues.vue'), meta: { auth: true, roles: ['admin'] } },
    { path: '/dev/websocket-manager', name: 'dev-ws-manager', component: () => import('./pages/AdminBareServer.vue'), meta: { auth: true, roles: ['tools_admin'] } },
    { path: '/queues', name: 'queues', component: () => import('./pages/Queues.vue'), meta: { auth: true } },
    { path: '/queues/create', name: 'queues-create', component: () => import('./pages/QueueCreate.vue'), meta: { auth: true } },
    { path: '/queues/:id/edit', name: 'queues-edit', component: () => import('./pages/QueueCreate.vue'), meta: { auth: true } },
    { path: '/queues/:id', name: 'queues-show', component: () => import('./pages/QueueShow.vue'), meta: { auth: true } },
    { path: '/cronbots', name: 'cronbots', component: () => import('./pages/Cronbots.vue'), meta: { auth: true } },
    { path: '/cronbots/create', name: 'cronbots-create', component: () => import('./pages/CronbotCreate.vue'), meta: { auth: true } },
    { path: '/cronbots/:id/edit', name: 'cronbots-edit', component: () => import('./pages/CronbotCreate.vue'), meta: { auth: true } },
    { path: '/cronbots/:id', name: 'cronbots-show', component: () => import('./pages/CronbotShow.vue'), meta: { auth: true } },
    { path: '/remote-richbot', name: 'remote-richbot-kiosk', component: () => import('./pages/RemoteRichbotKiosk.vue'), meta: { auth: true, bare: true, roles: ['remote_richbot_user', 'remote_richbot_admin'] } },
    { path: '/remote-richbots', name: 'remote-richbots', component: () => import('./pages/RemoteRichbots.vue'), meta: { auth: true, roles: ['remote_richbot_user', 'remote_richbot_admin'] } },
    { path: '/remote-richbots/:id', name: 'remote-richbot-show', component: () => import('./pages/RemoteRichbotShow.vue'), meta: { auth: true, roles: ['remote_richbot_user', 'remote_richbot_admin'] } },
    { path: '/integrations', name: 'integrations', component: () => import('./pages/Integrations.vue'), meta: { auth: true, roles: ['user'] } },
    { path: '/integrations/:id', name: 'integration-show', component: () => import('./pages/IntegrationShow.vue'), meta: { auth: true, roles: ['user'] } },
    ...placeholderRoutes.map((item) => ({
        path: item.path,
        name: item.name,
        component: () => import('./pages/Placeholder.vue'),
        meta: { auth: true, title: item.title, roles: item.roles },
    })),
];

const router = createRouter({
    history: createWebHistory('/app'),
    routes,
});

router.beforeEach(async (to) => {
    const cleaned = spaPath(to.fullPath);
    if (cleaned && cleaned !== to.fullPath) {
        return cleaned;
    }
    rememberMobileFromRoute(to);
    const session = useSessionStore();
    if (!session.user && localStorage.getItem('spa_token')) {
        await session.hydrate();
    }
    if (to.meta.auth && !session.isLoggedIn) {
        return { name: 'login', query: { redirect: to.fullPath } };
    }
    if ((to.name === 'login' || to.name === 'register') && session.isLoggedIn) {
        if (session.needsVerification) {
            return { name: 'verify' };
        }
        const redirect = to.query.redirect;
        if (typeof redirect === 'string' && redirect.startsWith('/') && !redirect.startsWith('//')) {
            return redirect;
        }
        return { name: 'home' };
    }
    if (to.meta.roles && session.isLoggedIn && !session.can(to.meta.roles)) {
        return { name: 'home' };
    }
    return true;
});

router.afterEach(() => {
    sessionStorage.removeItem('rb-spa-chunk-reload');
});

router.onError((error) => {
    const message = String(error?.message || error || '');
    const staleChunk = /dynamically imported module|Loading chunk|ChunkLoadError|Failed to fetch/i.test(message);
    if (!staleChunk) {
        return;
    }
    if (sessionStorage.getItem('rb-spa-chunk-reload')) {
        return;
    }
    sessionStorage.setItem('rb-spa-chunk-reload', '1');
    window.location.reload();
});

export default router;
