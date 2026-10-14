export function asList(data, keys = ['data', 'assistants', 'conversations', 'contacts', 'items']) {
    if (Array.isArray(data)) {
        return data;
    }
    if (!data || typeof data !== 'object') {
        return [];
    }
    for (const key of keys) {
        if (Array.isArray(data[key])) {
            return data[key];
        }
    }
    return [];
}

export function getPath(row, path) {
    return String(path).split('.').reduce((value, key) => (value == null ? value : value[key]), row);
}

export function queueSource(row) {
    if (!row) {
        return '';
    }
    if (row.type === 'webhook') {
        return row.source_label || 'Webhook';
    }
    return row.email || row.source_label || '';
}

export function filterRows(rows, query, paths) {
    const needle = String(query || '').trim().toLowerCase();
    if (!needle) {
        return rows;
    }
    return rows.filter((row) => paths.some((path) => String(getPath(row, path) ?? '').toLowerCase().includes(needle)));
}

export const APP_ZONE = 'America/Chicago';

function zoneOffsetMs(utcMs, timeZone) {
    const parts = new Intl.DateTimeFormat('en-US', {
        timeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(new Date(utcMs));
    const pick = (type) => Number(parts.find((part) => part.type === type)?.value || 0);
    const asUtc = Date.UTC(pick('year'), pick('month') - 1, pick('day'), pick('hour'), pick('minute'), pick('second'));
    return asUtc - utcMs;
}

export function parseAppDate(value) {
    if (!value) {
        return null;
    }
    if (value instanceof Date) {
        return Number.isNaN(value.getTime()) ? null : value;
    }
    const raw = String(value).trim();
    const naive = raw.match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?/);
    const zoned = /[zZ]$|[+-]\d{2}:?\d{2}$/.test(raw);
    if (naive && !zoned) {
        const wall = Date.UTC(+naive[1], +naive[2] - 1, +naive[3], +naive[4], +naive[5], +(naive[6] || 0));
        let offset = zoneOffsetMs(wall, APP_ZONE);
        let instant = wall - offset;
        const checked = zoneOffsetMs(instant, APP_ZONE);
        if (checked !== offset) {
            instant = wall - checked;
        }
        return new Date(instant);
    }
    const date = new Date(raw);
    return Number.isNaN(date.getTime()) ? null : date;
}

export function absoluteTime(value) {
    const date = parseAppDate(value);
    if (!date) {
        return value ? String(value) : '—';
    }
    return new Intl.DateTimeFormat('en-US', {
        timeZone: APP_ZONE,
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
        timeZoneName: 'short',
    }).format(date);
}

export function nextResetLabel(periodStart) {
    const match = String(periodStart || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!match) {
        return 'Resets monthly';
    }
    const date = new Date(Date.UTC(+match[1], +match[2] - 1, +match[3]));
    date.setUTCMonth(date.getUTCMonth() + 1);
    const label = new Intl.DateTimeFormat('en-US', {
        month: 'short',
        day: 'numeric',
        timeZone: 'UTC',
    }).format(date);
    return `Resets ${label}`;
}

export function toDatetimeLocal(value) {
    const date = parseAppDate(value);
    if (!date) {
        return '';
    }
    const parts = new Intl.DateTimeFormat('en-US', {
        timeZone: APP_ZONE,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(date);
    const pick = (type) => parts.find((part) => part.type === type)?.value || '00';
    return `${pick('year')}-${pick('month')}-${pick('day')}T${pick('hour')}:${pick('minute')}`;
}

export function relativeTime(value) {
    return absoluteTime(value);
}

export function scheduleWhen(value) {
    const rel = relativeTime(value);
    const abs = absoluteTime(value);
    if (!value || rel === '—' || rel === abs) {
        return rel;
    }
    return `${rel} · ${abs}`;
}

export function approvalSummary(row) {
    const args = row?.arguments && typeof row.arguments === 'object' ? row.arguments : {};
    const tool = String(row?.tool_name || 'change');
    const labels = {
        survey_campaign_start: 'Start survey campaign',
        survey_campaign_delete: 'Delete survey campaign',
        survey_campaign_contacts_add: 'Add contacts to survey campaign',
        survey_oneshot_send: 'Send survey',
        survey_start: 'Start survey',
        send_email: 'Send email',
        email_rich: 'Send email',
        send_sms: 'Send text',
        sms_send_admin: 'Send text',
    };
    const label = labels[tool] || tool.replace(/_/g, ' ');
    const name = args.name || args.title || args.subject || args.campaign_name || '';
    const id = args.campaign_id || args.survey_id || args.contact_id || args.appointment_id || args.meeting_id || args.document_id || '';
    const who = args.to || args.email || args.phone_number || args.phone || '';
    let text = label;
    if (id) {
        text += ` ${id}`;
    }
    if (name) {
        text += `: ${name}`;
    } else if (who) {
        text += `: ${formatPhone(who) || who}`;
    }
    return text;
}

export function formatBytes(bytes) {
    const n = Number(bytes);
    if (!Number.isFinite(n) || n < 0) {
        return '';
    }
    if (n < 1024) {
        return `${n} B`;
    }
    if (n < 1024 * 1024) {
        return `${n < 10 * 1024 ? (n / 1024).toFixed(1) : Math.round(n / 1024)} KB`;
    }
    return `${n < 10 * 1024 * 1024 ? (n / (1024 * 1024)).toFixed(1) : Math.round(n / (1024 * 1024))} MB`;
}

const SPA_PATH_ALIASES = {
    '/call': '/bare-call',
    '/phone-call': '/bare-call',
    '/image-generator': '/images',
    '/images-generator': '/images',
    '/my-assistants': '/assistants',
    '/my-tools': '/tools',
    '/assistant/chat': '/chat',
    '/admin/conversation-paths': '/admin/paths',
    '/admin/phone-trees': '/admin/paths',
    '/admin/sms': '/admin/twilio-status?tab=sms',
    '/sms': '/admin/twilio-status?tab=sms',
    '/sms-messages': '/admin/twilio-status?tab=sms',
    '/updates': '/feeds/updates',
};

/** Vue history is mounted at /app. Strip that prefix and map old slugs. */
export function spaPath(path) {
    if (path == null || path === '') {
        return path;
    }
    let raw = String(path).trim();
    if (/^https?:\/\//i.test(raw)) {
        try {
            const url = new URL(raw);
            raw = url.pathname + url.search;
        } catch {
            /* keep raw */
        }
    }
    raw = raw.replace(/^(?:\/app)+(?=\/|$)/i, '');
    if (raw === '' || raw === '/') {
        raw = '/';
    }
    const q = raw.indexOf('?');
    let pathname = q === -1 ? raw : raw.slice(0, q);
    const search = q === -1 ? '' : raw.slice(q);
    pathname = '/' + pathname.split('/').filter(Boolean).join('/');
    const mapped = SPA_PATH_ALIASES[pathname] || pathname;
    if (mapped.includes('?')) {
        return mapped;
    }
    return mapped + search;
}

export function formatAudioDuration(ms) {
    const n = Number(ms);
    if (!Number.isFinite(n) || n <= 0) {
        return '0 min';
    }
    const minutes = n / 60000;
    if (minutes < 1) {
        const seconds = Math.round(n / 1000);
        return `${seconds}s`;
    }
    if (minutes < 10) {
        return `${minutes.toFixed(1).replace(/\.0$/, '')} min`;
    }
    return `${Math.round(minutes)} min`;
}

export function formatUsdCents(value) {
    const n = Number(value);
    if (!Number.isFinite(n) || n < 0) {
        return '$0.00';
    }
    return `$${(n / 100).toFixed(2)}`;
}

export function tokenBudgetMessage(error) {
    const data = error?.data && typeof error.data === 'object' ? error.data : (error || {});
    const code = data.code || error?.code;
    if (error?.status === 402 || code === 'token_budget_exceeded') {
        return data.message || data.error || 'AI is paused. Buy a pack or ask an admin for a grant.';
    }
    return '';
}

export function explainApiError(error) {
    return tokenBudgetMessage(error) || error?.data?.error || error?.data?.message || error?.message || 'Request failed';
}

export function formatTokens(value) {
    const n = Number(value);
    if (!Number.isFinite(n) || n <= 0) {
        return '0';
    }
    if (n >= 1_000_000) {
        const m = n / 1_000_000;
        return `${m >= 10 ? Math.round(m) : m.toFixed(1).replace(/\.0$/, '')}M`;
    }
    if (n >= 10_000) {
        return `${Math.round(n / 1000)}k`;
    }
    if (n >= 1000) {
        return `${(n / 1000).toFixed(1).replace(/\.0$/, '')}k`;
    }
    return String(Math.round(n));
}

export function previewText(content) {
    if (content == null || content === '') {
        return '';
    }
    const raw = typeof content === 'string' ? content.trim() : '';
    if (raw.startsWith('{') || raw.startsWith('[')) {
        try {
            const parsed = JSON.parse(raw);
            const readable = readableJson(parsed);
            if (readable) {
                return snippet(readable);
            }
            return '';
        } catch {
            /* plain text that only looks like JSON */
        }
    }
    return snippet(messageText({ content }));
}

function readableJson(parsed) {
    if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
        return '';
    }
    if (parsed.name && (parsed.arguments || parsed.args || parsed.result || parsed.tool)) {
        return `Tool ${parsed.name}`;
    }
    for (const key of ['text', 'message', 'content']) {
        if (typeof parsed[key] === 'string' && parsed[key].trim() && !parsed[key].trim().startsWith('{')) {
            return parsed[key];
        }
    }
    return '';
}

export function formatPhone(value) {
    const raw = String(value || '').trim();
    if (!raw) {
        return '';
    }
    const digits = raw.replace(/\D/g, '');
    const national = digits.length === 11 && digits.startsWith('1') ? digits.slice(1) : digits;
    if (national.length === 10) {
        return `(${national.slice(0, 3)}) ${national.slice(3, 6)}-${national.slice(6)}`;
    }
    return raw;
}

export function countLabel(count, singular, plural = `${singular}s`) {
    const n = Number(count) || 0;
    return `${n} ${n === 1 ? singular : plural}`;
}

export function snippet(text, max = 90) {
    const clean = String(text || '').replace(/\s+/g, ' ').trim();
    if (!clean) {
        return '';
    }
    return clean.length > max ? `${clean.slice(0, max)}…` : clean;
}

export function statusTone(value) {
    const v = String(value || '').toLowerCase();
    if (['active', 'online', 'enabled', 'yes', 'public', 'success'].includes(v)) {
        return 'ok';
    }
    if (['draft', 'idle', 'paused', 'pending'].includes(v)) {
        return 'warn';
    }
    if (['inactive', 'offline', 'failed', 'archived', 'error'].includes(v)) {
        return 'bad';
    }
    return '';
}

export function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

export function renderMarkdown(text) {
    let html = escapeHtml(text);
    const blocks = [];
    html = html.replace(/```([\s\S]*?)```/g, (_, code) => {
        const token = `@@BLOCK${blocks.length}@@`;
        blocks.push(`<pre class="rb-md-pre"><code>${code.trim()}</code></pre>`);
        return token;
    });
    html = html.replace(/`([^`]+)`/g, '<code class="rb-md-code">$1</code>');
    html = html.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    html = html.replace(/\*([^*]+)\*/g, '<em>$1</em>');
    html = html.replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>');
    html = html.replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener">$1</a>');
    html = html.replace(/\n/g, '<br>');
    blocks.forEach((block, index) => {
        html = html.replace(`@@BLOCK${index}@@`, block);
    });
    return html;
}

export function approvalFromTool(content) {
    const parsed = parseToolMessage(content);
    const result = parsed.result && typeof parsed.result === 'object' ? parsed.result : {};
    const id = Number(result.approval_id || 0);
    if (!id) {
        return null;
    }
    return {
        id,
        pending: Boolean(result.pending_approval) && result.status !== 'approved' && result.status !== 'rejected',
        status: result.status || (result.pending_approval ? 'pending' : ''),
        tool: result.tool || parsed.name,
        arguments: result.arguments || parsed.args || {},
        message: result.message || '',
        result,
    };
}

export function toolRunFailed(result) {
    if (!result || typeof result !== 'object') {
        return false;
    }
    if (result.success === false || result.error) {
        return true;
    }
    const inner = result.result;
    return Boolean(inner && typeof inner === 'object' && (inner.success === false || inner.error));
}

export function toolRunError(result) {
    if (!result || typeof result !== 'object') {
        return '';
    }
    if (result.error) {
        return String(result.error);
    }
    if (result.success === false && result.message) {
        return String(result.message);
    }
    const inner = result.result;
    if (inner && typeof inner === 'object') {
        if (inner.error) {
            return String(inner.error);
        }
        if (inner.success === false && inner.message) {
            return String(inner.message);
        }
    }
    if (result.success === false) {
        return 'The tool ran but failed.';
    }
    return '';
}

export function parseToolMessage(content) {
    if (!content) {
        return { name: 'tool', result: '', args: null, failed: false };
    }
    if (typeof content === 'object') {
        return {
            name: content.name || 'tool',
            args: content.arguments || content.args || null,
            result: content.result ?? content,
            failed: Boolean(content.result?.error || content.error),
        };
    }
    try {
        const parsed = JSON.parse(content);
        if (parsed && typeof parsed === 'object') {
            return {
                name: parsed.name || 'tool',
                args: parsed.arguments || parsed.args || null,
                result: parsed.result ?? parsed,
                failed: Boolean(parsed.result?.error || parsed.error),
            };
        }
    } catch (e) {
        /* plain text */
    }
    return { name: 'tool', result: content, args: null, failed: false };
}

export function displayFromTool(content) {
    const parsed = parseToolMessage(content);
    const name = String(parsed.name || '');
    if (!['update_display', 'get_display'].includes(name) || parsed.failed) {
        return null;
    }
    const payload = parsed.result && typeof parsed.result === 'object' ? parsed.result : {};
    if (payload.success === false) {
        return null;
    }
    const data = payload.data && typeof payload.data === 'object' ? payload.data : payload;
    if (!data?.id) {
        return null;
    }
    return {
        id: data.id,
        name: data.name || 'main',
        html_document: data.html_document || '',
        content: data.content || '',
        audio_url: data.audio_url || null,
        share_url: data.share_url || '',
        app_url: data.app_url || `/displays/${data.id}`,
        updated_at: data.updated_at || null,
        preview: data.preview || '',
    };
}

function voicePayload(content) {
    if (content && typeof content === 'object' && typeof content.text === 'string' && content.source === 'voice') {
        return content;
    }
    if (typeof content !== 'string') {
        return null;
    }
    const raw = content.trim();
    if (!raw.startsWith('{')) {
        return null;
    }
    try {
        const parsed = JSON.parse(raw);
        if (parsed && typeof parsed === 'object' && parsed.source === 'voice' && typeof parsed.text === 'string') {
            return parsed;
        }
    } catch {
        /* plain */
    }
    return null;
}

export function messageText(row) {
    const voice = voicePayload(row?.content);
    if (voice) {
        return voice.text;
    }
    if (row?.content == null) {
        return '';
    }
    return typeof row.content === 'string' ? row.content : String(row.content);
}

export function messageSource(row) {
    if (row?.source) {
        return row.source;
    }
    return voicePayload(row?.content)?.source || '';
}

export function annotateMessages(rows) {
    return (Array.isArray(rows) ? rows : []).map((row) => ({
        ...row,
        source: messageSource(row) || row.source || '',
    }));
}

export function mergeThreadMessages(local, incoming) {
    const annotated = annotateMessages(incoming);
    const seen = new Set(annotated.map((row) => `${String(row.role || '').toLowerCase()}:${messageText(row)}`));
    const extras = [];
    for (const row of local || []) {
        if (row?.id && annotated.some((item) => String(item.id) === String(row.id))) {
            continue;
        }
        if (row?.streaming) {
            extras.push(row);
            continue;
        }
        if (!row?.id) {
            const key = `${String(row.role || '').toLowerCase()}:${messageText(row)}`;
            if (seen.has(key)) {
                continue;
            }
            extras.push(row);
        }
    }
    return [...annotated, ...extras];
}

export const PAGE_NOTE_TYPES = [
    { value: 'feature', label: 'Feature request' },
    { value: 'bug', label: 'Bug / issue' },
    { value: 'todo', label: 'To-do' },
    { value: 'design', label: 'Design idea' },
    { value: 'note', label: 'Note' },
];

export function pageNoteTypeLabel(type) {
    const key = type === 'issue' ? 'bug' : type;
    return PAGE_NOTE_TYPES.find((row) => row.value === key)?.label || type || 'Note';
}

export function pageNoteTypeClass(type) {
    const key = type === 'issue' ? 'bug' : type;
    if (key === 'bug') {
        return 'bad';
    }
    if (key === 'feature') {
        return 'ok';
    }
    if (key === 'todo') {
        return 'warn';
    }
    if (key === 'design') {
        return 'idea';
    }
    return '';
}

export function humanLabel(value) {
    if (!value) {
        return '';
    }
    const raw = String(value);
    if (!raw.includes('\\') && !/Executor$/i.test(raw)) {
        return raw;
    }
    const short = raw.split('\\').pop().replace(/Executor$/i, '');
    return short.replace(/([a-z0-9])([A-Z])/g, '$1 $2').replace(/[_-]+/g, ' ').trim() || raw;
}

export function contactName(row) {
    return row?.name
        || row?.pivot?.name
        || row?.contact_groups?.[0]?.name
        || row?.contactGroups?.[0]?.name
        || row?.email
        || row?.phone
        || 'Unnamed contact';
}

export function initials(value) {
    const parts = String(value || '').trim().split(/\s+/).filter(Boolean);
    if (!parts.length) {
        return '?';
    }
    return ((parts[0][0] || '') + (parts[1]?.[0] || parts[0][1] || '')).toUpperCase();
}

export function prettyJson(value) {
    if (value == null) {
        return '';
    }
    if (typeof value === 'string') {
        try {
            return JSON.stringify(JSON.parse(value), null, 2);
        } catch (e) {
            return value;
        }
    }
    try {
        return JSON.stringify(value, null, 2);
    } catch (e) {
        return String(value);
    }
}
