import { placeholderRoutes } from './nav';

// Map Vue route names to Easy mode page keys in config/easy_mode.php.
export const easyModeRoutes = {
    dashboard: { page: 'dashboard' },
    surveys: { page: 'surveys' },
    'survey-show': {
        page: 'survey-show',
        context(route) {
            return { survey_id: Number(route.params.id) };
        },
    },
    'survey-campaign': {
        page: 'survey-show',
        context(route) {
            return {
                survey_id: Number(route.params.id),
                campaign_id: route.params.campaignId ? Number(route.params.campaignId) : undefined,
            };
        },
    },
    assistants: { page: 'assistants' },
    'assistant-show': {
        page: 'assistant-show',
        context(route) {
            return { assistant_id: Number(route.params.id) };
        },
    },
    tools: { page: 'tools' },
    'tool-show': {
        page: 'tool-show',
        context(route) {
            return { tool_id: Number(route.params.id) };
        },
    },
    documents: { page: 'documents' },
    'admin-documents': { page: 'admin-documents' },
    'admin-document-show': {
        page: 'document-show',
        context(route) {
            return { document_id: Number(route.params.id) };
        },
    },
    'document-show': {
        page: 'document-show',
        context(route) {
            return { document_id: Number(route.params.id) };
        },
    },
    audio: { page: 'audio' },
    'audio-show': {
        page: 'audio-show',
        context(route) {
            return { audio_file_id: Number(route.params.id) };
        },
    },
    queues: { page: 'queues' },
    'queues-create': { page: 'queues' },
    'queues-show': {
        page: 'queue-show',
        context(route) {
            return { queue_id: Number(route.params.id) };
        },
    },
    'queues-edit': {
        page: 'queue-show',
        context(route) {
            return { queue_id: Number(route.params.id) };
        },
    },
    cronbots: { page: 'cronbots' },
    'cronbots-create': { page: 'cronbots' },
    'cronbots-show': {
        page: 'cronbot-show',
        context(route) {
            return { cronbot_id: Number(route.params.id) };
        },
    },
    'cronbots-edit': {
        page: 'cronbot-show',
        context(route) {
            return { cronbot_id: Number(route.params.id) };
        },
    },
    projects: { page: 'projects' },
    'project-show': {
        page: 'project-show',
        context(route) {
            return { project_id: Number(route.params.id) };
        },
    },
    appointments: { page: 'appointments' },
    'appointment-show': {
        page: 'appointment-show',
        context(route) {
            return { appointment_id: Number(route.params.id) };
        },
    },
    meetings: { page: 'meetings' },
    'meeting-show': {
        page: 'meeting-show',
        context(route) {
            return { meeting_id: Number(route.params.id) };
        },
    },
    contacts: { page: 'contacts' },
    'contact-show': {
        page: 'contact-show',
        context(route) {
            return { contact_id: Number(route.params.id) };
        },
    },
    integrations: { page: 'integrations' },
    'integration-show': {
        page: 'integration-show',
        context(route) {
            return { integration_id: Number(route.params.id) };
        },
    },
    skills: { page: 'skills' },
    'skill-show': {
        page: 'skill-show',
        context(route) {
            return { skill_id: Number(route.params.id) };
        },
    },
    paths: { page: 'conversation-paths' },
    'path-edit': {
        page: 'conversation-path-show',
        context(route) {
            return { path_id: Number(route.params.id) };
        },
    },
    profile: { page: 'profile' },
    'page-notes': { page: 'page-notes' },
    'page-note-show': {
        page: 'page-note-show',
        context(route) {
            return { page_note_id: Number(route.params.id) };
        },
    },
    conversations: { page: 'conversations' },
    feed: {
        page(route) {
            return route.params.slug === 'updates' ? 'updates' : 'page-notes';
        },
    },
    'mcp-servers': { page: 'mcp-servers' },
    'mcp-server-show': {
        page: 'mcp-servers',
        context(route) {
            return { mcp_server_id: Number(route.params.id) };
        },
    },
    'bare-call': { page: 'bare-call' },
    approvals: { page: 'approvals' },
    images: { page: 'images' },
    displays: { page: 'displays' },
    'display-show': {
        page: 'display-show',
        context(route) {
            return { display_id: Number(route.params.id) };
        },
    },
    notifications: { page: 'notifications' },
    'admin-dashboard': { page: 'admin-dashboard' },
    'admin-pages': { page: 'admin-pages' },
    'admin-users': { page: 'admin-users' },
    'admin-user-show': {
        page: 'admin-user-show',
        context(route) {
            return { user_id: Number(route.params.id) };
        },
    },
    'admin-audio': { page: 'admin-audio' },
    'admin-audio-show': {
        page: 'audio-show',
        context(route) {
            return { audio_file_id: Number(route.params.id) };
        },
    },
    'admin-scripts': { page: 'admin-scripts' },
    'script-show': {
        page: 'script-show',
        context(route) {
            return { script_id: Number(route.params.id) };
        },
    },
    'admin-bare': { page: 'admin-bare' },
    'admin-bare-dash': { page: 'admin-bare' },
    'dev-ws-manager': { page: 'admin-bare' },
    'admin-twilio': {
        page(route) {
            const tab = route.query.tab;
            return (tab === 'sms' || tab === 'send' || tab === 'twilio') ? 'sms' : 'admin-twilio';
        },
    },
    'admin-openai': { page: 'admin-openai' },
    'admin-email': { page: 'admin-email' },
    'admin-queues': { page: 'admin-queues' },
    'remote-richbots': { page: 'remote-richbots' },
    'remote-richbot-show': {
        page: 'remote-richbot-show',
        context(route) {
            return { remote_richbot_id: Number(route.params.id) };
        },
    },
    'admin-assistants': { page: 'admin-assistants' },
    'admin-orchestrators': { page: 'admin-orchestrators' },
    'admin-orchestrator-show': {
        page: 'admin-orchestrators',
        context(route) {
            return { orchestrator_id: Number(route.params.id) };
        },
    },
    'admin-playbooks': { page: 'admin-playbooks' },
    'admin-playbook-show': {
        page: 'admin-playbook-show',
        context(route) {
            return { playbook_id: Number(route.params.id) };
        },
    },
    'admin-tools': { page: 'admin-tools' },
    'admin-tool-groups': { page: 'admin-tool-groups' },
    'admin-tool-group-show': {
        page: 'admin-tool-group-show',
        context(route) {
            return { tool_group_id: Number(route.params.id) };
        },
    },
    'admin-skills': { page: 'admin-skills' },
    'admin-phone-numbers': { page: 'admin-phone-numbers' },
    'admin-phone-number': {
        page: 'admin-phone-number',
        context(route) {
            return { phone_number_id: Number(route.params.id) };
        },
    },
    'admin-paths': { page: 'conversation-paths' },
    'admin-path-edit': {
        page: 'conversation-path-show',
        context(route) {
            return { path_id: Number(route.params.id) };
        },
    },
};

placeholderRoutes.forEach((item) => {
    easyModeRoutes[item.name] = {
        page: 'admin-placeholder',
        context() {
            return { page_path: item.path };
        },
    };
});

export function easyModeForRoute(route, extra = {}) {
    const spec = easyModeRoutes[route.name];
    if (!spec) {
        return null;
    }
    const page = typeof spec.page === 'function' ? spec.page(route) : spec.page;
    return {
        page,
        context: { ...(spec.context ? spec.context(route) : {}), ...extra },
    };
}
