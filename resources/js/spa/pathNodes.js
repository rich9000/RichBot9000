export const VOICES = ['alloy', 'echo', 'fable', 'onyx', 'nova', 'shimmer'];

export const USER_DECISION_TYPES = [
    { value: 'dtmf', label: 'DTMF keypad' },
    { value: 'realtime', label: 'Realtime assistant' },
    { value: 'askandwait', label: 'Ask and wait' },
    { value: 'sms', label: 'SMS' },
    { value: 'email', label: 'Email' },
];

export const CONDITION_TYPES = [
    { value: 'valueExists', label: 'Value exists' },
    { value: 'hasProperty', label: 'Has property' },
    { value: 'propertyEquals', label: 'Property equals' },
    { value: 'script', label: 'Script' },
];

export const PALETTE = [
    {
        group: 'Entry',
        items: [
            { type: 'entry', subtype: 'root', label: 'Root entry' },
            { type: 'entry', subtype: 'chat', label: 'Chat entry' },
            { type: 'entry', subtype: 'twilioInbound', label: 'Twilio inbound' },
            { type: 'entry', subtype: 'twilioOutbound', label: 'Twilio outbound' },
        ],
    },
    {
        group: 'Talk',
        items: [
            { type: 'action', subtype: 'say', label: 'Say' },
            { type: 'action', subtype: 'play', label: 'Play audio' },
            { type: 'action', subtype: 'assistant', label: 'Assistant' },
        ],
    },
    {
        group: 'Tools & scripts',
        items: [
            { type: 'data', subtype: 'assistantTool', label: 'Run tool' },
            { type: 'action', subtype: 'script', label: 'Run script' },
        ],
    },
    {
        group: 'Branch',
        items: [
            { type: 'decision', subtype: 'user', label: 'User decision' },
            { type: 'decision', subtype: 'conditional', label: 'Conditional' },
        ],
    },
    {
        group: 'Send',
        items: [
            { type: 'action', subtype: 'sms', label: 'SMS' },
            { type: 'action', subtype: 'email', label: 'Email' },
        ],
    },
    {
        group: 'Call control',
        items: [
            { type: 'action', subtype: 'wait', label: 'Wait' },
            { type: 'action', subtype: 'transfer', label: 'Transfer' },
            { type: 'action', subtype: 'hangup', label: 'Hang up' },
        ],
    },
];

export const BRANCH_ACTIONS = [
    { type: 'action', subtype: 'say', label: 'Say' },
    { type: 'action', subtype: 'assistant', label: 'Assistant' },
    { type: 'data', subtype: 'assistantTool', label: 'Run tool' },
    { type: 'action', subtype: 'script', label: 'Script' },
    { type: 'action', subtype: 'transfer', label: 'Transfer' },
    { type: 'action', subtype: 'hangup', label: 'Hang up' },
];

const EDITABLE = new Set([
    'entry:root',
    'entry:chat',
    'entry:twilioInbound',
    'entry:twilioOutbound',
    'action:say',
    'action:play',
    'action:assistant',
    'action:script',
    'action:sms',
    'action:email',
    'action:wait',
    'action:transfer',
    'action:hangup',
    'data:assistantTool',
    'decision:user',
    'decision:conditional',
]);

const LABELS = {
    'entry:root': 'Root entry',
    'entry:chat': 'Chat entry',
    'entry:twilioInbound': 'Twilio inbound',
    'entry:twilioOutbound': 'Twilio outbound',
    'action:say': 'Say',
    'action:play': 'Play audio',
    'action:assistant': 'Assistant',
    'action:script': 'Run script',
    'action:sms': 'SMS',
    'action:email': 'Email',
    'action:wait': 'Wait',
    'action:transfer': 'Transfer',
    'action:hangup': 'Hang up',
    'data:assistantTool': 'Run tool',
    'decision:user': 'User decision',
    'decision:conditional': 'Conditional',
};

export function keyOf(node) {
    return `${node?.type || 'unknown'}:${node?.subtype || 'none'}`;
}

export function isEditable(node) {
    return EDITABLE.has(keyOf(node));
}

export function nodeLabel(node) {
    return LABELS[keyOf(node)] || `${node?.type || 'node'} / ${node?.subtype || 'unknown'}`;
}

export function makeId() {
    return `node-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 11)}`;
}

export function createToolSlot() {
    return { toolId: null, parameters: {}, pathStateKey: '' };
}

function emptyContent(type, subtype) {
    if (type === 'entry' && subtype === 'root') {
        return {
            settings: {
                maxTurns: 50,
                timeout: 1800,
                language: 'en',
            },
        };
    }
    if (type === 'entry' && subtype === 'chat') {
        return { welcomeMessage: '' };
    }
    if (type === 'entry' && subtype === 'twilioInbound') {
        return { phoneNumber: '', phoneNumberId: null };
    }
    if (type === 'entry' && subtype === 'twilioOutbound') {
        return { phoneNumber: '', phoneNumberId: null, initialMessage: '' };
    }
    if (subtype === 'say') {
        return { say_text: '', voice: 'alloy' };
    }
    if (subtype === 'play') {
        return { audioFileId: null, audioUrl: '', loopCount: 1 };
    }
    if (subtype === 'assistant') {
        return { assistantId: null, assistant_id: null, prompt: '' };
    }
    if (subtype === 'script') {
        return { scriptId: null };
    }
    if (subtype === 'sms') {
        return { smsType: 'user', phoneNumber: '', customerField: '', message: '' };
    }
    if (subtype === 'email') {
        return { emailType: 'user', emailAddress: '', customerField: '', subject: '', message: '' };
    }
    if (subtype === 'wait') {
        return { waitType: 'fixed', duration: 1, scriptId: null, timeout: 30 };
    }
    if (subtype === 'transfer') {
        return { phoneNumber: '' };
    }
    if (subtype === 'hangup') {
        return { reason: '' };
    }
    if (type === 'data' && subtype === 'assistantTool') {
        return { tools: [createToolSlot()] };
    }
    if (type === 'decision' && subtype === 'user') {
        return { userDecisionType: 'dtmf', message: '', audioFileId: null };
    }
    if (type === 'decision' && subtype === 'conditional') {
        return { conditionType: 'valueExists', returnType: 'boolean', variable: '', value: '', script: null, description: '' };
    }
    return {};
}

export function createNode(type, subtype) {
    const node = {
        id: makeId(),
        type,
        subtype,
        content: emptyContent(type, subtype),
    };
    if (type === 'entry' && subtype === 'root') {
        node.options = {
            chat: { enabled: true, welcomeMessage: '' },
            twilioInbound: { enabled: false, phoneNumber: '', phoneNumberId: null },
            twilioOutbound: { enabled: false, phoneNumber: '', phoneNumberId: null, initialMessage: '' },
        };
    }
    if (type === 'entry' && subtype === 'twilioOutbound') {
        node.options = { twilioOutbound: { enabled: true, phoneNumber: '', phoneNumberId: null, initialMessage: '' } };
    }
    if (type === 'decision') {
        node.actions = [];
    }
    return node;
}

export function duplicateNode(node) {
    const copy = normalizeNode(node);
    copy.id = makeId();
    delete copy._open;
    if (Array.isArray(copy.actions)) {
        copy.actions = copy.actions.map((action) => duplicateNode(action));
    }
    return copy;
}

export function pathStateKeyFromName(name) {
    return String(name || '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_|_$/g, '')
        .slice(0, 40);
}

export function nodeProblems(node, catalogs = {}) {
    const content = node?.content || {};
    const issues = [];
    switch (keyOf(node)) {
        case 'action:say':
            if (!String(content.say_text || '').trim()) {
                issues.push('No text');
            }
            break;
        case 'action:assistant':
            if (!(content.assistantId || content.assistant_id)) {
                issues.push('No assistant');
            }
            break;
        case 'action:script':
            if (!content.scriptId) {
                issues.push('No script');
            }
            break;
        case 'action:play':
            if (!content.audioFileId && !content.audioUrl) {
                issues.push('No audio');
            }
            break;
        case 'action:transfer':
            if (!content.phoneNumber) {
                issues.push('No number');
            }
            break;
        case 'action:sms':
            if (!String(content.message || content.body || '').trim()) {
                issues.push('No message');
            }
            if (content.smsType === 'phone' && !content.phoneNumber && !content.to) {
                issues.push('No number');
            }
            break;
        case 'action:email':
            if (!String(content.subject || '').trim()) {
                issues.push('No subject');
            }
            if (!String(content.message || content.body || '').trim()) {
                issues.push('No body');
            }
            if (content.emailType === 'address' && !content.emailAddress && !content.to) {
                issues.push('No address');
            }
            break;
        case 'data:assistantTool': {
            const slots = content.tools || [];
            if (!slots.some((slot) => slot.toolId)) {
                issues.push('No tool');
            } else {
                slots.forEach((slot) => {
                    const tool = (catalogs.tools || []).find((row) => String(row.id) === String(slot.toolId));
                    if (slot.toolId && !tool) {
                        issues.push('Unknown tool');
                    } else if (tool && (tool.source || 'native') !== 'mcp' && !toolReady(tool)) {
                        issues.push(`${tool.name} has no executor`);
                    } else if (tool) {
                        (tool.parameters || []).forEach((param) => {
                            if (param.required && !String(slot.parameters?.[param.name] || '').trim()) {
                                issues.push(`Missing ${param.name}`);
                            }
                        });
                    }
                });
            }
            break;
        }
        case 'decision:user':
            if (!content.message && !content.audioFileId) {
                issues.push('No prompt');
            }
            if (!(node.actions || []).length) {
                issues.push('No branches');
            }
            break;
        case 'decision:conditional':
            if (content.conditionType === 'script' && !content.script) {
                issues.push('No script');
            } else if (content.conditionType !== 'script' && !content.variable) {
                issues.push('No variable');
            }
            break;
        default:
            break;
    }
    return issues;
}

export function walkNodes(nodes, visit) {
    (nodes || []).forEach((node, index) => {
        visit(node, index, false);
        (node.actions || []).forEach((action, actionIndex) => visit(action, actionIndex, true, node, index));
    });
}

export function collectProblems(nodes, catalogs = {}) {
    const out = [];
    (nodes || []).forEach((node, index) => {
        const issues = nodeProblems(node, catalogs);
        if (issues.length) {
            out.push({ index, nested: false, issues });
        }
        (node.actions || []).forEach((action, actionIndex) => {
            const nestedIssues = nodeProblems(action, catalogs);
            if (nestedIssues.length) {
                out.push({ index, actionIndex, nested: true, issues: nestedIssues });
            }
        });
    });
    return out;
}

export function collectStateKeys(nodes) {
    const keys = [];
    walkNodes(nodes, (node) => {
        (node.content?.tools || []).forEach((slot) => {
            const key = String(slot.pathStateKey || '').replace(/^#/, '').trim();
            if (key) {
                keys.push(key);
            }
        });
    });
    return [...new Set(keys)];
}

export function nodeList(raw) {
    if (!raw) {
        return [];
    }
    if (Array.isArray(raw)) {
        return raw;
    }
    if (raw && Array.isArray(raw.nodes)) {
        return raw.nodes;
    }
    return [];
}

export function normalizeNode(raw) {
    const node = JSON.parse(JSON.stringify(raw || {}));
    node.id = node.id || makeId();
    node.type = node.type || 'action';
    node.subtype = node.subtype || '';
    if (!node.content || typeof node.content !== 'object' || Array.isArray(node.content)) {
        node.content = {};
    }
    if (node.welcomeMessage && !node.content.welcomeMessage) {
        node.content.welcomeMessage = node.welcomeMessage;
    }
    if (node.phoneNumber && !node.content.phoneNumber) {
        node.content.phoneNumber = node.phoneNumber;
    }
    if (node.content.assistant_id && !node.content.assistantId) {
        node.content.assistantId = node.content.assistant_id;
    }
    if (!node.content.message && node.content.body) {
        node.content.message = node.content.body;
    }
    if (!node.content.phoneNumber && node.content.to && node.subtype === 'sms') {
        node.content.phoneNumber = node.content.to;
    }
    if (!node.content.emailAddress && node.content.to && node.subtype === 'email') {
        node.content.emailAddress = node.content.to;
    }
    if (node.type === 'entry' && node.subtype === 'root') {
        node.options = {
            chat: { enabled: false, welcomeMessage: '', ...(node.options?.chat || {}) },
            twilioInbound: { enabled: false, phoneNumber: '', phoneNumberId: null, ...(node.options?.twilioInbound || {}) },
            twilioOutbound: { enabled: false, phoneNumber: '', phoneNumberId: null, initialMessage: '', ...(node.options?.twilioOutbound || {}) },
        };
    }
    if (node.type === 'decision' && !Array.isArray(node.actions)) {
        node.actions = [];
    }
    if (node.type === 'decision' && Array.isArray(node.actions)) {
        node.actions = node.actions.map((action) => normalizeNode(action));
    }
    if ((node.type === 'data' || node.subtype === 'assistantTool') && !Array.isArray(node.content.tools)) {
        if (node.content.toolId) {
            node.content.tools = [{
                toolId: node.content.toolId,
                parameters: node.content.parameters || {},
                pathStateKey: node.content.pathStateKey || '',
            }];
        } else {
            node.content.tools = node.content.tools || [];
        }
    }
    return node;
}

export function normalizeNodes(raw) {
    return nodeList(raw).map((node) => normalizeNode(node));
}

function findById(rows, id) {
    return (rows || []).find((row) => String(row.id) === String(id));
}

export function serializeNode(node, catalogs = {}) {
    const out = JSON.parse(JSON.stringify(node));
    delete out._open;
    const content = out.content || {};
    if (out.subtype === 'assistant') {
        const id = content.assistantId || content.assistant_id || null;
        content.assistantId = id ? Number(id) : null;
        content.assistant_id = content.assistantId;
    }
    if (out.subtype === 'script') {
        const script = findById(catalogs.scripts, content.scriptId);
        if (script?.path) {
            content.script = script.path;
        }
    }
    if (out.subtype === 'sms') {
        content.body = content.message || content.body || '';
        if (content.smsType === 'phone') {
            content.to = content.phoneNumber || content.to || '';
        }
    }
    if (out.subtype === 'email') {
        content.body = content.message || content.body || '';
        if (content.emailType === 'address') {
            content.to = content.emailAddress || content.to || '';
        }
    }
    if (out.subtype === 'conditional' && content.script) {
        const script = findById(catalogs.scripts, content.script);
        if (script?.path && !content.scriptPath) {
            content.scriptPath = script.path;
        }
    }
    out.content = content;
    if (Array.isArray(out.actions)) {
        out.actions = out.actions.map((action) => serializeNode(action, catalogs));
    }
    return out;
}

export function serializeNodes(nodes, catalogs = {}) {
    return (nodes || []).map((node) => serializeNode(node, catalogs));
}

export function nodeSummary(node, catalogs = {}) {
    const content = node?.content || {};
    const assistants = catalogs.assistants || [];
    const tools = catalogs.tools || [];
    const scripts = catalogs.scripts || [];
    const audioFiles = catalogs.audioFiles || [];
    switch (keyOf(node)) {
        case 'action:say':
            return content.say_text ? snippet(content.say_text, 60) : 'No text';
        case 'action:play': {
            const audio = findById(audioFiles, content.audioFileId);
            return audio?.name || content.audioUrl || 'No audio';
        }
        case 'action:assistant': {
            const assistant = findById(assistants, content.assistantId || content.assistant_id);
            return assistant?.name || 'No assistant';
        }
        case 'action:script': {
            const script = findById(scripts, content.scriptId);
            return script?.name || 'No script';
        }
        case 'action:sms':
            return content.message ? snippet(content.message, 50) : 'No message';
        case 'action:email':
            return content.subject || snippet(content.message, 50) || 'No subject';
        case 'action:wait':
            return content.waitType === 'condition' ? 'Until condition' : `${content.duration || 0}s`;
        case 'action:transfer':
            return content.phoneNumber || 'No number';
        case 'action:hangup':
            return content.reason || 'End call';
        case 'data:assistantTool': {
            const names = (content.tools || []).map((slot) => findById(tools, slot.toolId)?.name).filter(Boolean);
            return names.length ? names.join(', ') : 'No tools';
        }
        case 'decision:user':
            return content.message ? snippet(content.message, 50) : (content.userDecisionType || 'dtmf');
        case 'decision:conditional':
            return content.variable || content.conditionType || 'No condition';
        case 'entry:chat':
            return content.welcomeMessage ? snippet(content.welcomeMessage, 50) : 'Chat';
        case 'entry:twilioInbound':
            return content.phoneNumber || 'Inbound';
        case 'entry:twilioOutbound':
            return content.phoneNumber || node.options?.twilioOutbound?.phoneNumber || 'Outbound';
        case 'entry:root': {
            const options = node.options || {};
            const enabled = ['chat', 'twilioInbound', 'twilioOutbound'].filter((key) => options[key]?.enabled);
            return enabled.length ? enabled.join(', ') : 'No channels';
        }
        default:
            return keyOf(node);
    }
}

function snippet(text, max) {
    const clean = String(text || '').replace(/\s+/g, ' ').trim();
    if (!clean) {
        return '';
    }
    return clean.length > max ? `${clean.slice(0, max)}…` : clean;
}

export function lineLabel(row) {
    const kind = row?.provider === 'sip_max_uc' ? 'SIP' : 'Twilio';
    const did = row?.settings?.public_did ? ` → ${row.settings.public_did}` : '';
    const number = row?.e164 || row?.number || '';
    return `${row?.name || 'Line'} · ${number}${did} · ${kind} · ${row?.direction || 'both'}`;
}

function last10(value) {
    const digits = String(value || '').replace(/\D/g, '');
    return digits.length >= 10 ? digits.slice(-10) : '';
}

export function numberChoices(lines, twilioNumbers, slot) {
    const options = [];
    const seen = new Set();
    for (const row of lines || []) {
        options.push({ key: `line:${row.id}`, label: lineLabel(row) });
        for (const value of [row.e164, row.number, row.settings?.public_did]) {
            const digits = last10(value);
            if (digits) {
                seen.add(digits);
            }
        }
    }
    for (const row of twilioNumbers || []) {
        if (row?.voice === false) {
            continue;
        }
        const number = String(row?.phone_number || '');
        const digits = last10(number);
        if (!digits || seen.has(digits)) {
            continue;
        }
        seen.add(digits);
        const name = String(row.friendly_name || '').trim();
        const prefix = name && last10(name) !== digits ? `${name} · ` : '';
        options.push({ key: `twilio:${number}`, label: `${prefix}${number} · Twilio` });
    }
    const current = String(slot?.phoneNumber || '').trim();
    const currentDigits = last10(current);
    if (currentDigits && !seen.has(currentDigits)) {
        options.push({ key: `current:${current}`, label: `${current} · on this path` });
    }
    return options;
}

export function numberChoiceKey(slot, lines, twilioNumbers) {
    if (slot?.phoneNumberId) {
        const row = (lines || []).find((line) => String(line.id) === String(slot.phoneNumberId));
        if (row) {
            return `line:${row.id}`;
        }
    }
    const digits = last10(slot?.phoneNumber);
    if (!digits) {
        return '';
    }
    const twilio = (twilioNumbers || []).find((row) => row?.voice !== false && last10(row?.phone_number) === digits);
    if (twilio?.phone_number) {
        return `twilio:${twilio.phone_number}`;
    }
    const saved = (lines || []).find((row) => [row.e164, row.number, row.settings?.public_did].some((value) => last10(value) === digits));
    if (saved) {
        return `line:${saved.id}`;
    }
    return `current:${String(slot.phoneNumber).trim()}`;
}

export function applyNumberChoice(slot, key, lines, twilioNumbers) {
    if (!slot) {
        return;
    }
    const value = String(key || '');
    if (value.startsWith('line:')) {
        applyLine(slot, value.slice(5), lines);
        return;
    }
    if (value.startsWith('twilio:')) {
        slot.phoneNumberId = null;
        slot.phoneNumber = value.slice(7);
        return;
    }
    if (value.startsWith('current:')) {
        slot.phoneNumberId = null;
        slot.phoneNumber = value.slice(8);
        return;
    }
    slot.phoneNumberId = null;
    slot.phoneNumber = '';
}

export function applyLine(slot, id, lines) {
    const row = (lines || []).find((line) => String(line.id) === String(id));
    if (!slot) {
        return;
    }
    slot.phoneNumberId = row ? Number(row.id) : null;
    slot.phoneNumber = row ? (row.e164 || row.settings?.public_did || row.number || '') : '';
}

export function toolReady(tool) {
    if (!tool) {
        return false;
    }
    if ((tool.source || 'native') === 'mcp') {
        return true;
    }
    return Boolean(tool.executor_class && (tool.executor_method || tool.name));
}
