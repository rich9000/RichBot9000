<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { api } from '../api/client';
import { relativeTime, snippet } from '../format';
import { useChatStore } from '../stores/chat';
import { useEasyModeStore } from '../stores/easyMode';
import LoadingState from '../components/LoadingState.vue';

const route = useRoute();
const chat = useChatStore();
const easy = useEasyModeStore();

const queue = ref(null);
const error = ref('');
const notice = ref('');
const loading = ref(true);
const stepping = ref(false);
const saving = ref(false);
const rotating = ref(false);
const rotatingCallback = ref(false);
const copiedKey = ref('');
const openId = ref(null);
const howOpen = ref(false);

const items = computed(() => queue.value?.items || []);
const steps = computed(() => queue.value?.normalized_steps || queue.value?.steps || []);
const isWebhook = computed(() => queue.value?.type === 'webhook');
const webhookUrl = computed(() => queue.value?.webhook_url || '');
const callbackSource = computed(() => queue.value?.callback_source || 'request');
const usesRequestCallback = computed(() => callbackSource.value !== 'queue');
const usesQueueCallback = computed(() => callbackSource.value !== 'request');
const resultCols = computed(() => (isWebhook.value ? 8 : 5));
const envelopeExample = `{
  "ok": true,
  "id": 6,
  "external_id": "comment-991",
  "status": "processed",
  "queued": false,
  "result": {
    "allow": false,
    "categories": ["bullying"],
    "severity": "medium",
    "reason": "Insult directed at a person"
  }
}`;
const curlSync = computed(() => `curl -sS -X POST '${webhookUrl.value}?wait=1' \\
  -H 'Content-Type: application/json' \\
  -d '{"id":"comment-1","text":"the user message"}'`);
const curlPollPost = computed(() => `curl -sS -X POST '${webhookUrl.value}' \\
  -H 'Content-Type: application/json' \\
  -d '{"id":"comment-1","text":"the user message"}'`);
const curlPollGet = computed(() => `curl -sS '${webhookUrl.value}/items/{id}'`);
const curlCallback = computed(() => usesRequestCallback.value
    ? `curl -sS -X POST '${webhookUrl.value}' \\
  -H 'Content-Type: application/json' \\
  -d '{"id":"comment-1","text":"the user message","callback_url":"https://your-site.example/hooks/moderation"}'`
    : `curl -sS -X POST '${webhookUrl.value}' \\
  -H 'Content-Type: application/json' \\
  -d '{"id":"comment-1","text":"the user message"}'`);

async function load() {
    const data = await api.get(`/queues/${route.params.id}`);
    queue.value = data;
    easy.setTitle(data.name || '');
}

onMounted(async () => {
    try {
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        loading.value = false;
    }
});
watch(() => easy.revision, () => {
    if (!route.params.id) {
        return;
    }
    load().catch((e) => { error.value = e.data?.message || e.message; });
});
watch(() => String(route.params.id || ''), () => {
    if (!route.params.id) {
        return;
    }
    load().catch((e) => { error.value = e.data?.message || e.message; });
});

async function toggle() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/queues/${route.params.id}`, { is_active: !queue.value.is_active });
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        saving.value = false;
    }
}

async function step() {
    error.value = '';
    notice.value = '';
    stepping.value = true;
    try {
        const data = await api.post(`/queues/${route.params.id}/step`, {});
        notice.value = data.message || 'Done.';
        await load();
        if (data.item?.id) {
            openId.value = data.item.id;
        }
    } catch (e) {
        try {
            await load();
            if (!queue.value?.last_error) {
                error.value = e.data?.message || e.message;
            }
        } catch {
            error.value = e.data?.message || e.message;
        }
    } finally {
        stepping.value = false;
    }
}

function toggleItem(id) {
    openId.value = openId.value === id ? null : id;
}

async function copyText(key, text) {
    if (!text) {
        return;
    }
    try {
        await navigator.clipboard.writeText(text);
        copiedKey.value = key;
        setTimeout(() => {
            if (copiedKey.value === key) {
                copiedKey.value = '';
            }
        }, 1600);
    } catch {
        error.value = 'Could not copy.';
    }
}

async function rotateCallbackToken() {
    if (!confirm('Generate a new callback token? Your site must start accepting the new Bearer token.')) {
        return;
    }
    error.value = '';
    rotatingCallback.value = true;
    try {
        await api.post(`/queues/${route.params.id}/callback-token`, {});
        await load();
        notice.value = 'New callback token generated.';
        copiedKey.value = '';
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        rotatingCallback.value = false;
    }
}

async function rotateWebhook() {
    if (!confirm('Generate a new POST URL? The old one will stop working, including copied curls.')) {
        return;
    }
    error.value = '';
    rotating.value = true;
    try {
        await api.post(`/queues/${route.params.id}/webhook-token`, {});
        await load();
        notice.value = 'New webhook URL generated. Update any stored curls.';
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        rotating.value = false;
    }
}

function assistantName(step) {
    return step.assistant_name || step.conversation_path_name || (step.handler === 'conversation_path' ? 'Path' : 'Assistant');
}

function rowVerdict(row) {
    const verdict = row?.verdict;
    if (verdict && typeof verdict === 'object' && Object.prototype.hasOwnProperty.call(verdict, 'allow')) {
        return verdict;
    }
    return null;
}

function pretty(value) {
    try {
        return JSON.stringify(value, null, 2);
    } catch {
        return String(value ?? '');
    }
}

function allowClass(verdict) {
    if (!verdict) {
        return '';
    }
    return verdict.allow ? 'ok' : 'bad';
}

function severityClass(severity) {
    if (severity === 'high') {
        return 'bad';
    }
    if (severity === 'medium' || severity === 'low') {
        return 'warn';
    }
    return 'ok';
}

function callbackClass(status) {
    if (status === 'sent') {
        return 'ok';
    }
    if (status === 'failed') {
        return 'bad';
    }
    return '';
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/queues">My Queue</RouterLink>
            <h1>{{ queue?.name || 'Queue' }}</h1>
            <p class="rb-muted">{{ queue?.type_label || 'Richbot9000 Email' }} · {{ isWebhook ? 'POST webhook' : queue?.email }}</p>
        </div>
        <div class="rb-row-actions">
            <RouterLink class="rb-btn ghost" :to="'/queues/' + route.params.id + '/edit'">Edit</RouterLink>
            <button class="rb-btn ghost" type="button" :disabled="stepping" @click="step">{{ stepping ? 'Stepping…' : 'Step' }}</button>
            <button class="rb-btn" type="button" :disabled="saving" @click="toggle">{{ queue?.is_active ? 'Turn off' : 'Turn on' }}</button>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <p v-if="notice" class="rb-ok">{{ notice }}</p>
    <LoadingState v-if="loading" label="Loading queue…" />
    <template v-else-if="queue">
        <div class="rb-stats">
            <div class="rb-stat">
                <span class="rb-muted">Status</span>
                <strong><span class="rb-pill" :class="queue.is_active ? 'ok' : 'bad'">{{ queue.is_active ? 'on' : 'off' }}</span></strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">{{ queue.playbook ? 'Playbook' : 'Steps' }}</span>
                <strong>{{ queue.playbook?.name || steps.length }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Items</span>
                <strong>{{ queue.items_count ?? items.length }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Last run</span>
                <strong>{{ relativeTime(queue.last_run_at) }}</strong>
            </div>
        </div>
        <p v-if="queue.last_error" class="rb-error">{{ queue.last_error }}</p>

        <section v-if="isWebhook" class="rb-card rb-howto">
            <div class="rb-card-head">
                <h2>
                    <button class="rb-howto-toggle" type="button" :aria-expanded="howOpen" @click="howOpen = !howOpen">
                        How it works
                        <span class="rb-muted">{{ howOpen ? 'Hide' : 'Show' }}</span>
                    </button>
                </h2>
                <div class="rb-row-actions">
                    <button class="rb-btn sm ghost" type="button" :disabled="!webhookUrl" @click="copyText('url', webhookUrl)">{{ copiedKey === 'url' ? 'Copied' : 'Copy' }}</button>
                    <button class="rb-btn sm ghost" type="button" :disabled="rotating" @click="rotateWebhook">{{ rotating ? 'Rotating…' : 'New URL' }}</button>
                </div>
            </div>
            <input class="rb-input" :value="webhookUrl" readonly>
            <p v-if="!howOpen" class="rb-muted">POST JSON here. Expand for sync (?wait=1), poll, callback, and curls. New URL invalidates copied curls.</p>
            <template v-if="howOpen">
            <p class="rb-muted">New URL invalidates copied curls below. Update any site that posts here.</p>

            <h3>Overview</h3>
            <p>POST JSON (or form fields) to this URL. The body is assistant context, same as an email. The assistant returns a verdict (<code>allow</code>, <code>categories</code>, <code>severity</code>, <code>reason</code>). You get that verdict three ways; pick per request.</p>

            <h3>Queue on vs off</h3>
            <p>Off still accepts posts (they sit pending). Step processes the next pending item. On processes inbound automatically. <code>wait</code> or a callback (from this queue or the request) processes <strong>this item now</strong>, even if the queue is off.</p>

            <h3>Sync (blocking)</h3>
            <p>Add <code>?wait=1</code> or <code>"wait": true</code>. The HTTP call waits until the assistant finishes, then returns <strong>200</strong> with <code>result</code>. If it takes too long (~45s), you get <strong>202</strong> and <code>id</code> — poll. Use this for a comment form that must allow/deny before publish.</p>
            <div class="rb-row-actions">
                <button class="rb-btn sm ghost" type="button" :disabled="!webhookUrl" @click="copyText('sync', curlSync)">{{ copiedKey === 'sync' ? 'Copied' : 'Copy' }}</button>
            </div>
            <pre class="rb-md-pre">{{ curlSync }}</pre>

            <h3>Poll</h3>
            <p>Default POST (no wait) returns <strong>202</strong> <code>{ id, status, queued: true }</code> and <code>result</code> is null. Then GET <code>{{ webhookUrl }}/items/{id}</code> (numeric id from the POST, or their <code>id</code> / <code>wh-…</code>). Repeat until <code>status</code> is <code>processed</code> or <code>failed</code>. Public GET returns only the envelope, not the chat.</p>
            <div class="rb-row-actions">
                <button class="rb-btn sm ghost" type="button" :disabled="!webhookUrl" @click="copyText('poll-post', curlPollPost)">{{ copiedKey === 'poll-post' ? 'Copied' : 'Copy POST' }}</button>
                <button class="rb-btn sm ghost" type="button" :disabled="!webhookUrl" @click="copyText('poll-get', curlPollGet)">{{ copiedKey === 'poll-get' ? 'Copied' : 'Copy GET' }}</button>
            </div>
            <pre class="rb-md-pre">{{ curlPollPost }}</pre>
            <pre class="rb-md-pre">{{ curlPollGet }}</pre>

            <h3>Callback</h3>
            <p>After the item is processed, we POST the same envelope to a callback URL. Source is selectable on Edit:</p>
            <ul>
                <li><strong>Each request</strong> — put <code>callback_url</code> in the JSON (https only).</li>
                <li><strong>This queue</strong> — always use the URL stored on this queue. Callers cannot override it.</li>
                <li><strong>Request, else this queue</strong> — use the body’s <code>callback_url</code> when present, otherwise the stored URL.</li>
            </ul>
            <p>The assistant does not pass a URL. Combine with <code>wait</code> if they also want the blocking response. Outbound POSTs send <code>Authorization: Bearer {callback token}</code> so your site can verify it came from this endpoint. No localhost or private IPs. Failed callbacks leave <code>callback_error</code> on the item (you can still poll).</p>
            <div class="rb-row-actions">
                <button class="rb-btn sm ghost" type="button" :disabled="!webhookUrl" @click="copyText('callback', curlCallback)">{{ copiedKey === 'callback' ? 'Copied' : 'Copy' }}</button>
            </div>
            <pre class="rb-md-pre">{{ curlCallback }}</pre>

            <h3>Request body</h3>
            <p><code>text</code> (or any JSON — the whole body is context), <code>id</code> (idempotency; retries with the same id do not create a second item), <code>callback_url</code>, <code>wait</code>, plus optional <code>from</code>/<code>email</code> and <code>event</code>/<code>subject</code>/<code>title</code> for the results table. The <code>Idempotency-Key</code> header is the same as <code>id</code>.</p>

            <h3>Response envelope</h3>
            <p><code>status</code>: pending / processing / processed / failed. <code>result</code> is null until processed.</p>
            <div class="rb-row-actions">
                <button class="rb-btn sm ghost" type="button" @click="copyText('envelope', envelopeExample)">{{ copiedKey === 'envelope' ? 'Copied' : 'Copy' }}</button>
            </div>
            <pre class="rb-md-pre">{{ envelopeExample }}</pre>

            <h3>Assistant / tool</h3>
            <p>The step prompt should tell the assistant to call <code>webhook_respond</code> with only allow, categories, severity, reason. If it instead replies with that JSON, we still parse it. Attach <code>webhook_respond</code> to the assistant used in the first step.</p>
            </template>
        </section>

        <section v-if="isWebhook" class="rb-card">
            <div class="rb-card-head">
                <h2>Callback</h2>
                <div class="rb-row-actions">
                    <button v-if="queue.callback_token" class="rb-btn sm ghost" type="button" @click="copyText('cb-token', queue.callback_token)">{{ copiedKey === 'cb-token' ? 'Copied' : 'Copy token' }}</button>
                    <button class="rb-btn sm ghost" type="button" :disabled="rotatingCallback" @click="rotateCallbackToken">{{ rotatingCallback ? 'Rotating…' : 'New token' }}</button>
                    <RouterLink class="rb-btn sm ghost" :to="'/queues/' + route.params.id + '/edit'">Edit</RouterLink>
                </div>
            </div>
            <p><span class="rb-pill">{{ queue.callback_source_label || 'Each request' }}</span></p>
            <p class="rb-muted">{{ callbackSource === 'queue' ? 'Always this URL. Request callback_url is ignored.' : (callbackSource === 'request_or_queue' ? 'Use callback_url on the POST when present, otherwise this URL.' : 'Callers pass callback_url on the POST. A stored URL is unused until you change source.') }}</p>
            <label v-if="usesQueueCallback || queue.callback_url">Callback URL</label>
            <input v-if="usesQueueCallback || queue.callback_url" class="rb-input" :value="queue.callback_url || ''" readonly>
            <p v-else class="rb-muted">No stored URL. Set one on Edit if you want this-queue callbacks.</p>
            <label>Callback token</label>
            <input class="rb-input" :value="queue.callback_token || ''" readonly>
            <p class="rb-muted">We send this as <code>Authorization: Bearer</code> on the outbound POST. It is separate from the inbound webhook URL token.</p>
        </section>

        <section class="rb-card">
            <div class="rb-card-head"><h2>Steps</h2></div>
            <table v-if="steps.length" class="rb-table">
                <thead><tr><th>#</th><th>Handler</th><th>Prompt</th><th>Context</th></tr></thead>
                <tbody>
                    <tr v-for="(stepRow, index) in steps" :key="index">
                        <td>{{ index + 1 }}</td>
                        <td>
                            <span class="rb-pill">{{ stepRow.handler === 'conversation_path' ? 'path' : 'assistant' }}</span>
                            {{ assistantName(stepRow) }}
                        </td>
                        <td class="rb-clip">{{ snippet(stepRow.prompt || '—', 80) }}</td>
                        <td><span class="rb-pill" :class="stepRow.build_context === false ? '' : 'ok'">{{ stepRow.build_context === false ? 'source only' : 'builds context' }}</span></td>
                    </tr>
                </tbody>
            </table>
        </section>

        <section class="rb-card">
            <div class="rb-card-head"><h2>Results</h2></div>
            <table v-if="items.length" class="rb-table">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>From</th>
                        <th>Subject</th>
                        <th>Status</th>
                        <th v-if="isWebhook">Allow</th>
                        <th v-if="isWebhook">Severity</th>
                        <th v-if="isWebhook">Callback</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <template v-for="row in items" :key="row.id">
                        <tr class="rb-click-row" @click="toggleItem(row.id)">
                            <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                            <td>{{ row.from_address || '—' }}</td>
                            <td>
                                <div>{{ row.subject || '(no subject)' }}</div>
                                <div class="rb-muted">{{ snippet(row.result_text || rowVerdict(row)?.reason || '', 90) }}</div>
                            </td>
                            <td><span class="rb-pill" :class="row.status === 'processed' ? 'ok' : 'bad'">{{ row.status }}</span></td>
                            <td v-if="isWebhook">
                                <span v-if="rowVerdict(row)" class="rb-pill" :class="allowClass(rowVerdict(row))">{{ rowVerdict(row).allow ? 'allow' : 'deny' }}</span>
                                <span v-else class="rb-muted">—</span>
                            </td>
                            <td v-if="isWebhook">
                                <span v-if="rowVerdict(row)?.severity" class="rb-pill" :class="severityClass(rowVerdict(row).severity)">{{ rowVerdict(row).severity }}</span>
                                <span v-else class="rb-muted">—</span>
                            </td>
                            <td v-if="isWebhook">
                                <span v-if="row.callback_status" class="rb-pill" :class="callbackClass(row.callback_status)">{{ row.callback_status }}</span>
                                <span v-else class="rb-muted">—</span>
                            </td>
                            <td class="rb-row-actions">
                                <button v-if="row.conversation_id" class="rb-btn sm ghost" type="button" @click.stop="chat.openConversation(row.conversation_id)">Chat</button>
                            </td>
                        </tr>
                        <tr v-if="openId === row.id">
                            <td :colspan="resultCols">
                                <p v-if="row.error" class="rb-error">{{ row.error }}</p>
                                <p v-if="row.callback_error" class="rb-error">Callback: {{ row.callback_error }}</p>
                                <pre v-if="rowVerdict(row)" class="rb-md-pre">{{ pretty(rowVerdict(row)) }}</pre>
                                <table v-if="row.step_results?.length" class="rb-table">
                                    <thead><tr><th>Step</th><th>Result</th><th></th></tr></thead>
                                    <tbody>
                                        <tr v-for="stepRow in row.step_results" :key="stepRow.step">
                                            <td>
                                                {{ stepRow.step }}
                                                <span class="rb-pill" :class="stepRow.status === 'processed' ? 'ok' : 'bad'">{{ stepRow.status }}</span>
                                            </td>
                                            <td>
                                                <div class="rb-clip">{{ snippet(stepRow.result_text || stepRow.error || '—', 240) }}</div>
                                            </td>
                                            <td>
                                                <button v-if="stepRow.conversation_id" class="rb-btn sm ghost" type="button" @click="chat.openConversation(stepRow.conversation_id)">Chat</button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                                <p v-else class="rb-muted">{{ snippet(row.result_text || 'No step output.', 400) }}</p>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
            <p v-else class="rb-empty">{{ isWebhook ? 'No webhooks processed yet. POST to the URL, then Step once to test, then turn the queue on.' : 'No mail processed yet. Step once to test, then turn the queue on.' }}</p>
        </section>
    </template>
</template>
