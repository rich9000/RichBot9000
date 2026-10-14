<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { RouterLink, onBeforeRouteLeave, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { asList } from '../format';
import {
    PALETTE,
    collectProblems,
    collectStateKeys,
    createNode,
    duplicateNode,
    nodeLabel,
    normalizeNodes,
    serializeNodes,
} from '../pathNodes';
import PathNodeCard from '../components/PathNodeCard.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const route = useRoute();
const router = useRouter();
const listPath = computed(() => (route.path.startsWith('/admin/') ? '/admin/paths' : '/paths'));
const { loading, withLoad } = usePageLoad();
const easy = useEasyModeStore();

const name = ref('');
const description = ref('');
const nodes = ref([]);
const assistants = ref([]);
const tools = ref([]);
const scripts = ref([]);
const audioFiles = ref([]);
const phoneNumbers = ref([]);
const error = ref('');
const saved = ref('');
const saving = ref(false);
const insertAfter = ref(null);
const snapshot = ref('');
const listEl = ref(null);

const catalogs = computed(() => ({
    assistants: assistants.value,
    tools: tools.value,
    scripts: scripts.value,
    audioFiles: audioFiles.value,
    phoneNumbers: phoneNumbers.value,
}));

const pathId = computed(() => Number(route.params.id));
const payload = computed(() => JSON.stringify({
    name: name.value,
    description: description.value,
    nodes: serializeNodes(nodes.value, catalogs.value),
}));
const dirty = computed(() => snapshot.value !== '' && payload.value !== snapshot.value);
const issues = computed(() => collectProblems(nodes.value, catalogs.value));
const stateKeys = computed(() => collectStateKeys(nodes.value));
const inboundNumbers = computed(() => {
    const out = [];
    for (const node of nodes.value) {
        if (node.type === 'entry' && node.subtype === 'twilioInbound' && node.content?.phoneNumber) {
            out.push(node.content.phoneNumber);
        }
        if (node.type === 'entry' && node.subtype === 'root' && node.options?.twilioInbound?.phoneNumber) {
            out.push(node.options.twilioInbound.phoneNumber);
        }
    }
    return [...new Set(out)];
});
const insertHint = computed(() => {
    if (insertAfter.value === -1) {
        return 'Adds go at the start.';
    }
    if (insertAfter.value == null || !nodes.value[insertAfter.value]) {
        return 'Adds go at the end.';
    }
    if (insertAfter.value === nodes.value.length - 1) {
        return 'Adds go at the end.';
    }
    const node = nodes.value[insertAfter.value];
    return `Adds go after step ${insertAfter.value + 1} (${nodeLabel(node)}).`;
});

function markClean() {
    snapshot.value = payload.value;
}

async function loadCatalogs() {
    const wasClean = snapshot.value !== '' && !dirty.value;
    const [catalog, toolRows, scriptRows, audio, lines] = await Promise.all([
        api.get('/admin/catalog/assistants?picker=1').catch(() => api.get('/me/assistants?picker=1')),
        api.get('/tools?picker=1').catch(() => []),
        api.get('/scripts').catch(() => []),
        api.get('/audio-files?all=1').catch(() => []),
        api.get('/phone-numbers?pick=1').catch(() => []),
    ]);
    assistants.value = asList(catalog, ['assistants', 'data']);
    tools.value = asList(toolRows, ['data']);
    scripts.value = asList(scriptRows, ['data']);
    audioFiles.value = asList(audio, ['data']);
    phoneNumbers.value = asList(lines);
    if (wasClean || snapshot.value === '') {
        markClean();
    }
}

async function load() {
    const path = await api.get(`/conversation-paths/${pathId.value}`);
    name.value = path.name || '';
    description.value = path.description || '';
    easy.setTitle(path.name || '');
    nodes.value = normalizeNodes(path.nodes);
    insertAfter.value = nodes.value.length ? nodes.value.length - 1 : -1;
    if (nodes.value.length === 1) {
        nodes.value[0]._open = true;
    }
    markClean();
    loadCatalogs().catch((e) => {
        error.value = e.data?.message || e.message;
    });
}

onMounted(async () => {
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
    window.addEventListener('keydown', onKey);
    window.addEventListener('beforeunload', onUnload);
});

onUnmounted(() => {
    window.removeEventListener('keydown', onKey);
    window.removeEventListener('beforeunload', onUnload);
});

onBeforeRouteLeave(() => {
    if (!dirty.value) {
        return true;
    }
    return window.confirm('This path has unsaved changes. Leave anyway?');
});

function onKey(event) {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
        event.preventDefault();
        if (!saving.value && dirty.value) {
            save();
        }
    }
}

function onUnload(event) {
    if (!dirty.value) {
        return;
    }
    event.preventDefault();
    event.returnValue = '';
}

function addNode(type, subtype) {
    const node = createNode(type, subtype);
    node._open = true;
    const at = insertAfter.value == null ? nodes.value.length : insertAfter.value + 1;
    nodes.value.splice(at, 0, node);
    insertAfter.value = at;
    error.value = '';
    saved.value = '';
    focusNode(at);
}

function focusNode(index, nestedIndex = null) {
    nextTick(() => {
        const cards = listEl.value?.querySelectorAll('.rb-path-node:not(.nested)');
        let card = cards?.[index];
        if (nestedIndex != null) {
            card = card?.querySelectorAll('.rb-path-node.nested')?.[nestedIndex] || card;
        }
        card?.scrollIntoView({ block: 'center', behavior: 'smooth' });
        card?.querySelector('textarea, input:not([type=checkbox]), select')?.focus();
    });
}

function reviewIssues() {
    const first = issues.value[0];
    if (!first) {
        return;
    }
    const node = nodes.value[first.index];
    if (node) {
        node._open = true;
        if (first.nested && node.actions?.[first.actionIndex]) {
            node.actions[first.actionIndex]._open = true;
        }
    }
    insertAfter.value = first.index;
    focusNode(first.index, first.nested ? first.actionIndex : null);
}

function removeNode(index) {
    nodes.value.splice(index, 1);
    if (insertAfter.value == null || insertAfter.value < 0) {
        return;
    }
    if (insertAfter.value === index) {
        insertAfter.value = index > 0 ? index - 1 : (nodes.value.length ? 0 : -1);
    } else if (insertAfter.value > index) {
        insertAfter.value -= 1;
    }
}

function moveNode(index, delta) {
    const next = index + delta;
    if (next < 0 || next >= nodes.value.length) {
        return;
    }
    const [row] = nodes.value.splice(index, 1);
    nodes.value.splice(next, 0, row);
    if (insertAfter.value === index) {
        insertAfter.value = next;
    }
}

function copyNode(index) {
    const copy = duplicateNode(nodes.value[index]);
    copy._open = true;
    nodes.value.splice(index + 1, 0, copy);
    insertAfter.value = index + 1;
}

function setAllOpen(value) {
    nodes.value.forEach((node) => {
        node._open = value;
        (node.actions || []).forEach((action) => {
            action._open = value;
        });
    });
}

async function save() {
    if (issues.value.length && !confirm(`This path has ${issues.value.length} warning${issues.value.length === 1 ? '' : 's'}. Save anyway?`)) {
        reviewIssues();
        return;
    }
    error.value = '';
    saved.value = '';
    saving.value = true;
    try {
        await api.put(`/conversation-paths/${pathId.value}`, {
            name: name.value,
            description: description.value,
            nodes: serializeNodes(nodes.value, catalogs.value),
        });
        saved.value = 'Saved.';
        markClean();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function remove() {
    if (!confirm(`Delete path “${name.value}”?`)) {
        return;
    }
    snapshot.value = payload.value;
    try {
        await api.del(`/conversation-paths/${pathId.value}`);
        router.push(listPath.value);
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

watch(payload, () => {
    if (saved.value) {
        saved.value = '';
    }
});
</script>

<template>
    <div class="rb-path-editor">
        <div class="rb-path-sticky">
            <div class="rb-header">
                <div>
                    <RouterLink class="rb-back" :to="listPath">Conversation Paths</RouterLink>
                    <h1>{{ name || 'Conversation path' }}</h1>
                    <p v-if="inboundNumbers.length" class="rb-muted" style="margin:0.25rem 0 0">Inbound DID {{ inboundNumbers.join(', ') }} — Twilio starts this path when that number is called.</p>
                </div>
                <div class="rb-row-actions">
                    <a class="rb-btn ghost" href="/webapp">Classic UI</a>
                    <button class="rb-btn danger" type="button" @click="remove">Delete</button>
                    <button class="rb-btn" type="button" :disabled="saving || !dirty" @click="save">
                        {{ saving ? 'Saving…' : (dirty ? 'Save' : 'Saved') }}
                    </button>
                </div>
            </div>
            <p v-if="error" class="rb-error">{{ error }}</p>
            <p v-else-if="saved" class="rb-ok">{{ saved }}</p>
            <p v-else-if="dirty" class="rb-muted">Unsaved changes · Ctrl+S</p>
            <div v-if="!loading" class="rb-path-palette">
                <div v-for="group in PALETTE" :key="group.group" class="rb-path-palette-inline">
                    <span>{{ group.group }}</span>
                    <button
                        v-for="item in group.items"
                        :key="item.subtype"
                        class="rb-btn sm ghost"
                        type="button"
                        @click="addNode(item.type, item.subtype)"
                    >{{ item.label }}</button>
                </div>
            </div>
            <p v-if="!loading" class="rb-muted rb-path-insert-hint">
                {{ insertHint }}
                <button v-if="insertAfter !== -1 && nodes.length" class="rb-btn sm ghost" type="button" @click="insertAfter = -1">Add at start</button>
                <button v-if="insertAfter != null && insertAfter !== nodes.length - 1" class="rb-btn sm ghost" type="button" @click="insertAfter = nodes.length ? nodes.length - 1 : -1">Add at end</button>
                <button v-if="issues.length" class="rb-btn sm ghost" type="button" @click="reviewIssues">{{ issues.length }} warning{{ issues.length === 1 ? '' : 's' }}</button>
            </p>
        </div>

        <LoadingState v-if="loading" label="Loading path…" />
        <template v-else>
            <section class="rb-card rb-form-compact">
                <label>Name
                    <input v-model="name" class="rb-input" required>
                </label>
                <label>Description
                    <textarea v-model="description" class="rb-textarea" placeholder="What this path does"></textarea>
                </label>
            </section>

            <div class="rb-row-actions" style="margin:0 0 0.75rem">
                <span class="rb-muted">{{ nodes.length }} node{{ nodes.length === 1 ? '' : 's' }}</span>
                <button class="rb-btn sm ghost" type="button" @click="setAllOpen(true)">Expand all</button>
                <button class="rb-btn sm ghost" type="button" @click="setAllOpen(false)">Collapse all</button>
            </div>

            <section ref="listEl" class="rb-path-list">
                <button
                    class="rb-path-gutter"
                    :class="{ on: insertAfter === -1 }"
                    type="button"
                    @click="insertAfter = -1"
                >Insert at start</button>
                <template v-for="(node, index) in nodes" :key="node.id || index">
                    <PathNodeCard
                        :node="node"
                        :index="index"
                        :catalogs="catalogs"
                        :state-keys="stateKeys"
                        :can-move-up="index > 0"
                        :can-move-down="index < nodes.length - 1"
                        :insert-here="insertAfter === index"
                        @remove="removeNode(index)"
                        @move-up="moveNode(index, -1)"
                        @move-down="moveNode(index, 1)"
                        @duplicate="copyNode(index)"
                        @insert-after="insertAfter = index"
                    />
                    <button
                        class="rb-path-gutter"
                        :class="{ on: insertAfter === index }"
                        type="button"
                        @click="insertAfter = index"
                    >After step {{ index + 1 }}</button>
                </template>
                <p v-if="!nodes.length" class="rb-empty">No nodes yet. Use the buttons above — a root entry, then say / tool / assistant steps.</p>
            </section>
        </template>
    </div>
</template>
