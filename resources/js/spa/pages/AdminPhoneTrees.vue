<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { useEasyModeStore } from '../stores/easyMode';
import { asList, filterRows, relativeTime, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const ACTION_TYPES = [
    { value: 'menu', label: 'Go to menu' },
    { value: 'number', label: 'Transfer to number' },
    { value: 'assistant', label: 'Talk to assistant' },
    { value: 'audio_file', label: 'Play audio' },
    { value: 'script', label: 'Run script' },
    { value: 'websocket', label: 'WebSocket' },
];

const { loading, withLoad } = usePageLoad();
const route = useRoute();
const router = useRouter();
const easy = useEasyModeStore();
const rows = ref([]);
const selected = ref(null);
const assistants = ref([]);
const audioFiles = ref([]);
const error = ref('');
const q = ref('');
const showTree = ref(false);
const showMenu = ref(false);
const showOption = ref(false);
const showNumber = ref(false);
const advancedTree = ref(false);
const advancedMenu = ref(false);
const advancedOption = ref(false);
const editingMenu = ref(null);
const editingOption = ref(null);
const optionMenu = ref(null);

const treeForm = reactive(emptyTree());
const menuForm = reactive(emptyMenu());
const optionForm = reactive(emptyOption());
const numberForm = reactive({ phone_number: '', description: '', is_active: true });

const shown = computed(() => filterRows(rows.value, q.value, ['name', 'description']));
const menus = computed(() => selected.value?.menus || []);
const numbers = computed(() => selected.value?.numbers || []);
const calls = computed(() => selected.value?.calls || []);

function unwrap(data) {
    return data?.data ?? data;
}

function emptyTree() {
    return {
        id: null,
        name: '',
        description: '',
        welcome_message: 'Hello. Please make a selection.',
        timeout_message: 'I did not get that. Please try again.',
        invalid_input_message: 'That is not a valid option.',
        max_retries: 3,
        timeout_seconds: 5,
        is_active: true,
    };
}

function emptyMenu() {
    return {
        id: null,
        name: '',
        description: '',
        prompt_message: '',
        welcome_message: '',
        timeout_message: '',
        invalid_input_message: '',
        max_retries: 3,
        timeout_seconds: 5,
        order: 0,
        is_active: true,
        parent_menu_id: '',
        assistant_id: '',
        transfer_number: '',
        finish_menu_id: '',
        disconnect_on_finish: false,
        speak_options: true,
    };
}

function emptyOption() {
    return {
        id: null,
        digit: '',
        description: '',
        action_type: 'menu',
        target_id: '',
        assistant_id: '',
        welcome_message: '',
        welcome_audio_id: '',
        finish_menu_id: '',
        order: 0,
        is_active: true,
        pipeline_id: '',
    };
}

function assign(target, source) {
    Object.keys(target).forEach((key) => {
        target[key] = source[key] ?? target[key];
    });
}

function nid(value) {
    return value === '' || value == null ? null : Number(value);
}

function actionLabel(type) {
    return ACTION_TYPES.find((row) => row.value === type)?.label || type;
}

function optionTarget(row) {
    if (row.action_type === 'assistant') {
        return row.assistant?.name || row.target?.name || `#${row.target_id}`;
    }
    if (row.action_type === 'number') {
        return row.target?.phone_number || `#${row.target_id}`;
    }
    return row.target?.name || row.finish_menu?.name || `#${row.target_id}`;
}

function optionTargets() {
    const type = optionForm.action_type;
    if (type === 'menu') {
        return menus.value.map((row) => ({ id: row.id, label: row.name }));
    }
    if (type === 'number') {
        return numbers.value.map((row) => ({ id: row.id, label: row.phone_number + (row.description ? ` (${row.description})` : '') }));
    }
    if (type === 'assistant') {
        return assistants.value.map((row) => ({ id: row.id, label: row.name }));
    }
    if (type === 'audio_file') {
        return audioFiles.value.map((row) => ({ id: row.id, label: row.name }));
    }
    if (type === 'script') {
        return (selected.value?.scripts || []).map((row) => ({ id: row.id, label: row.name }));
    }
    if (type === 'websocket') {
        return (selected.value?.websockets || []).map((row) => ({ id: row.id, label: row.name || row.endpoint_url }));
    }
    return [];
}

async function load() {
    const [trees, catalog, audio] = await Promise.all([
        api.get('/phone-trees'),
        api.get('/admin/catalog/assistants').catch(() => api.get('/me/assistants')),
        api.get('/audio-files').catch(() => []),
    ]);
    rows.value = asList(trees, ['data']);
    assistants.value = asList(catalog, ['assistants', 'data']);
    audioFiles.value = asList(audio, ['data']);
    const id = Number(route.params.id);
    if (id && selected.value?.id !== id) {
        const match = rows.value.find((row) => Number(row.id) === id);
        if (match) {
            await openTree(match);
            return;
        }
    }
    if (selected.value) {
        const next = rows.value.find((row) => row.id === selected.value.id);
        selected.value = next || selected.value;
        if (selected.value?.name) {
            easy.setTitle(selected.value.name);
        }
    }
}

async function openTree(row) {
    error.value = '';
    try {
        const data = await api.get(`/phone-trees/${row.id}`);
        selected.value = unwrap(data);
        easy.setTitle(selected.value?.name || row.name || '');
        if (String(route.params.id || '') !== String(row.id)) {
            router.replace('/admin/phone-trees/' + row.id);
        }
    } catch (e) {
        error.value = e.data?.message || e.message;
        selected.value = row;
    }
}

function openCreateTree() {
    error.value = '';
    advancedTree.value = false;
    assign(treeForm, emptyTree());
    showTree.value = true;
}

function openEditTree() {
    if (!selected.value) {
        return;
    }
    error.value = '';
    advancedTree.value = false;
    assign(treeForm, { ...emptyTree(), ...selected.value });
    showTree.value = true;
}

async function saveTree() {
    error.value = '';
    const payload = {
        name: treeForm.name,
        description: treeForm.description,
        welcome_message: treeForm.welcome_message,
        timeout_message: treeForm.timeout_message,
        invalid_input_message: treeForm.invalid_input_message,
        max_retries: Number(treeForm.max_retries) || 3,
        timeout_seconds: Number(treeForm.timeout_seconds) || 5,
        is_active: Boolean(treeForm.is_active),
    };
    try {
        const data = treeForm.id
            ? await api.put(`/phone-trees/${treeForm.id}`, payload)
            : await api.post('/phone-trees', payload);
        showTree.value = false;
        await load();
        await openTree(unwrap(data));
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    }
}

async function removeTree(row) {
    if (!confirm(`Delete phone tree “${row.name}”?`)) {
        return;
    }
    try {
        await api.del(`/phone-trees/${row.id}`);
        if (selected.value?.id === row.id) {
            selected.value = null;
        }
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

function openCreateMenu() {
    error.value = '';
    advancedMenu.value = false;
    editingMenu.value = null;
    assign(menuForm, {
        ...emptyMenu(),
        prompt_message: selected.value?.welcome_message || '',
        welcome_message: selected.value?.welcome_message || '',
        timeout_message: selected.value?.timeout_message || '',
        invalid_input_message: selected.value?.invalid_input_message || '',
        parent_menu_id: selected.value?.root_menu_id ? String(selected.value.root_menu_id) : '',
        order: menus.value.length,
    });
    showMenu.value = true;
}

function openEditMenu(menu) {
    error.value = '';
    advancedMenu.value = false;
    editingMenu.value = menu;
    assign(menuForm, {
        ...emptyMenu(),
        ...menu,
        parent_menu_id: menu.parent_menu_id ? String(menu.parent_menu_id) : '',
        assistant_id: menu.assistant_id ? String(menu.assistant_id) : '',
        finish_menu_id: menu.finish_menu_id ? String(menu.finish_menu_id) : '',
    });
    showMenu.value = true;
}

function menuPayload() {
    return {
        name: menuForm.name,
        description: menuForm.description,
        prompt_message: menuForm.prompt_message || menuForm.welcome_message,
        welcome_message: menuForm.welcome_message,
        timeout_message: menuForm.timeout_message,
        invalid_input_message: menuForm.invalid_input_message,
        max_retries: Number(menuForm.max_retries) || 3,
        timeout_seconds: Number(menuForm.timeout_seconds) || 5,
        order: Number(menuForm.order) || 0,
        is_active: Boolean(menuForm.is_active),
        parent_menu_id: nid(menuForm.parent_menu_id),
        assistant_id: nid(menuForm.assistant_id),
        transfer_number: menuForm.transfer_number || null,
        finish_menu_id: nid(menuForm.finish_menu_id),
        disconnect_on_finish: Boolean(menuForm.disconnect_on_finish),
        speak_options: Boolean(menuForm.speak_options),
    };
}

async function saveMenu() {
    error.value = '';
    const treeId = selected.value.id;
    try {
        if (editingMenu.value) {
            await api.put(`/phone-trees/${treeId}/menus/${editingMenu.value.id}`, menuPayload());
        } else {
            await api.post(`/phone-trees/${treeId}/menus`, menuPayload());
        }
        showMenu.value = false;
        await openTree(selected.value);
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    }
}

async function removeMenu(menu) {
    if (!confirm(`Delete menu “${menu.name}”?`)) {
        return;
    }
    try {
        await api.del(`/phone-trees/${selected.value.id}/menus/${menu.id}`);
        await openTree(selected.value);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

function openCreateOption(menu) {
    error.value = '';
    advancedOption.value = false;
    optionMenu.value = menu;
    editingOption.value = null;
    assign(optionForm, {
        ...emptyOption(),
        digit: String((menu.options?.length || 0) + 1).slice(-1),
        order: menu.options?.length || 0,
        target_id: menus.value[0] ? String(menus.value[0].id) : '',
    });
    showOption.value = true;
}

function openEditOption(menu, option) {
    error.value = '';
    advancedOption.value = Boolean(option.welcome_message || option.welcome_audio_id || option.finish_menu_id || option.pipeline_id);
    optionMenu.value = menu;
    editingOption.value = option;
    assign(optionForm, {
        ...emptyOption(),
        ...option,
        target_id: option.target_id ? String(option.target_id) : '',
        assistant_id: option.assistant_id ? String(option.assistant_id) : '',
        welcome_audio_id: option.welcome_audio_id ? String(option.welcome_audio_id) : '',
        finish_menu_id: option.finish_menu_id ? String(option.finish_menu_id) : '',
    });
    showOption.value = true;
}

function optionPayload() {
    const targetId = optionForm.action_type === 'assistant'
        ? (nid(optionForm.target_id) || nid(optionForm.assistant_id))
        : nid(optionForm.target_id);
    return {
        digit: optionForm.digit,
        description: optionForm.description || `Press ${optionForm.digit}`,
        action_type: optionForm.action_type,
        target_id: targetId,
        assistant_id: optionForm.action_type === 'assistant' ? targetId : nid(optionForm.assistant_id),
        welcome_message: optionForm.welcome_message || null,
        welcome_audio_id: nid(optionForm.welcome_audio_id),
        finish_menu_id: nid(optionForm.finish_menu_id),
        order: Number(optionForm.order) || 0,
        is_active: Boolean(optionForm.is_active),
        pipeline_id: optionForm.pipeline_id || null,
        phone_tree_menu_id: optionMenu.value.id,
    };
}

async function saveOption() {
    error.value = '';
    const treeId = selected.value.id;
    const menuId = optionMenu.value.id;
    try {
        if (editingOption.value) {
            await api.put(`/phone-trees/${treeId}/menus/${menuId}/options/${editingOption.value.id}`, optionPayload());
        } else {
            await api.post(`/phone-trees/${treeId}/menus/${menuId}/options`, optionPayload());
        }
        showOption.value = false;
        await openTree(selected.value);
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    }
}

async function removeOption(menu, option) {
    if (!confirm(`Delete option ${option.digit}?`)) {
        return;
    }
    try {
        await api.del(`/phone-trees/${selected.value.id}/menus/${menu.id}/options/${option.id}`);
        await openTree(selected.value);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

function openCreateNumber() {
    error.value = '';
    numberForm.phone_number = '';
    numberForm.description = '';
    numberForm.is_active = true;
    showNumber.value = true;
}

async function saveNumber() {
    error.value = '';
    try {
        await api.post(`/phone-trees/${selected.value.id}/numbers`, { ...numberForm });
        showNumber.value = false;
        await openTree(selected.value);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function removeNumber(row) {
    if (!confirm(`Remove ${row.phone_number}?`)) {
        return;
    }
    try {
        await api.del(`/phone-trees/${selected.value.id}/numbers/${row.id}`);
        await openTree(selected.value);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

onMounted(async () => {
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.message;
    }
});
watch(() => String(route.params.id || ''), () => {
    load().catch((e) => { error.value = e.message; });
});
watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Phone Trees</h1>
            <p class="rb-muted">IVR menus callers hear. Bind a Twilio number, then add keypad options. If the same DID is set as a conversation-path inbound number, the path answers instead of this tree.</p>
        </div>
        <button class="rb-btn" type="button" @click="openCreateTree">Add phone tree</button>
    </div>
    <p v-if="error && !showTree && !showMenu && !showOption && !showNumber" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search phone trees…">

    <LoadingState v-if="loading" label="Loading phone trees…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Name</th><th>Menus</th><th>Numbers</th><th>Status</th><th></th></tr></thead>
            <tbody>
                <tr
                    v-for="row in shown"
                    :key="row.id"
                    class="rb-click-row"
                    :class="{ 'rb-row-on': selected?.id === row.id }"
                    @click="openTree(row)"
                >
                    <td>
                        <strong>{{ row.name }}</strong>
                        <div class="rb-muted rb-clip">{{ snippet(row.description || row.welcome_message, 80) }}</div>
                    </td>
                    <td>{{ row.menus?.length || 0 }}</td>
                    <td>{{ row.numbers?.length || 0 }}</td>
                    <td><span class="rb-pill" :class="row.is_active ? 'ok' : 'bad'">{{ row.is_active ? 'active' : 'off' }}</span></td>
                    <td class="rb-row-actions">
                        <button class="rb-btn sm ghost" type="button" @click.stop="openTree(row)">Open</button>
                        <button class="rb-btn sm danger" type="button" @click.stop="removeTree(row)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No phone trees match.' : 'No phone trees yet.' }}</p>
    </div>

    <template v-if="selected">
        <div class="rb-header" style="margin-top:1.25rem">
            <div>
                <h2 style="margin:0">{{ selected.name }}</h2>
                <p class="rb-muted">{{ selected.description || selected.welcome_message }}</p>
            </div>
            <div class="rb-row-actions">
                <button class="rb-btn ghost" type="button" @click="openEditTree">Edit tree</button>
                <button class="rb-btn" type="button" @click="openCreateMenu">Add menu</button>
            </div>
        </div>

        <div class="rb-grid">
            <section class="rb-card">
                <div class="rb-card-head">
                    <h2>Twilio numbers</h2>
                    <button class="rb-btn sm" type="button" @click="openCreateNumber">Add number</button>
                </div>
                <p class="rb-muted">Inbound DID that should land on this tree.</p>
                <p v-if="!numbers.length" class="rb-empty">No numbers bound yet.</p>
                <div v-for="row in numbers" :key="row.id" class="rb-option-row">
                    <span class="rb-pill" :class="row.is_active ? 'ok' : ''">{{ row.is_active ? 'on' : 'off' }}</span>
                    <div>
                        <strong>{{ row.phone_number }}</strong>
                        <div class="rb-muted">{{ row.description }}</div>
                    </div>
                    <button class="rb-btn sm danger" type="button" @click="removeNumber(row)">Remove</button>
                </div>
            </section>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Recent calls</h2></div>
                <p v-if="!calls.length" class="rb-empty">No calls on this tree yet.</p>
                <table v-else class="rb-table">
                    <thead><tr><th>From</th><th>Status</th><th>When</th></tr></thead>
                    <tbody>
                        <tr v-for="row in calls" :key="row.id">
                            <td>{{ row.from_number }}</td>
                            <td><span class="rb-pill">{{ row.status || '—' }}</span></td>
                            <td class="rb-nowrap">{{ relativeTime(row.start_time || row.created_at) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>

        <section class="rb-card">
            <div class="rb-card-head"><h2>Menus</h2></div>
            <p v-if="!menus.length" class="rb-empty">No menus.</p>
            <article v-for="menu in menus" :key="menu.id" class="rb-page-note-item" style="margin-bottom:0.75rem">
                <div class="rb-page-note-item-head">
                    <div>
                        <strong>{{ menu.name }}</strong>
                        <span v-if="selected.root_menu_id === menu.id" class="rb-pill ok">root</span>
                        <div class="rb-muted rb-clip">{{ menu.prompt_message || menu.welcome_message }}</div>
                    </div>
                    <div class="rb-row-actions">
                        <button class="rb-btn sm" type="button" @click="openCreateOption(menu)">Add option</button>
                        <button class="rb-btn sm ghost" type="button" @click="openEditMenu(menu)">Edit</button>
                        <button class="rb-btn sm danger" type="button" @click="removeMenu(menu)">Delete</button>
                    </div>
                </div>
                <p v-if="!(menu.options || []).length" class="rb-empty">No keypad options yet.</p>
                <div v-for="opt in menu.options || []" :key="opt.id" class="rb-option-row">
                    <strong>{{ opt.digit }}</strong>
                    <div>
                        {{ opt.description || actionLabel(opt.action_type) }}
                        <div class="rb-muted">{{ actionLabel(opt.action_type) }} → {{ optionTarget(opt) }}</div>
                    </div>
                    <div class="rb-row-actions">
                        <button class="rb-btn sm ghost" type="button" @click="openEditOption(menu, opt)">Edit</button>
                        <button class="rb-btn sm danger" type="button" @click="removeOption(menu, opt)">Delete</button>
                    </div>
                </div>
            </article>
        </section>
    </template>

    <FormModal v-if="showTree" :title="treeForm.id ? 'Edit phone tree' : 'Create phone tree'" @close="showTree = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveTree">
            <label>Name</label>
            <input v-model="treeForm.name" class="rb-input" required autofocus>
            <label>Description</label>
            <input v-model="treeForm.description" class="rb-input">
            <label>Welcome / prompt</label>
            <textarea v-model="treeForm.welcome_message" class="rb-textarea" required></textarea>
            <label class="rb-switch" style="padding-left:0"><input v-model="treeForm.is_active" type="checkbox"> Active</label>
            <button class="rb-advanced-toggle" type="button" @click="advancedTree = !advancedTree">
                {{ advancedTree ? 'Hide advanced' : 'Advanced' }}
            </button>
            <div v-if="advancedTree" class="rb-advanced">
                <label>Timeout message</label>
                <textarea v-model="treeForm.timeout_message" class="rb-textarea"></textarea>
                <label>Invalid input message</label>
                <textarea v-model="treeForm.invalid_input_message" class="rb-textarea"></textarea>
                <label>Max retries</label>
                <input v-model="treeForm.max_retries" class="rb-input" type="number" min="1">
                <label>Timeout (seconds)</label>
                <input v-model="treeForm.timeout_seconds" class="rb-input" type="number" min="1">
            </div>
            <button class="rb-btn" type="submit">{{ treeForm.id ? 'Save tree' : 'Create tree' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showMenu" :title="editingMenu ? 'Edit menu' : 'Add menu'" @close="showMenu = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveMenu">
            <label>Name</label>
            <input v-model="menuForm.name" class="rb-input" required autofocus>
            <label>What the caller hears</label>
            <textarea v-model="menuForm.prompt_message" class="rb-textarea" placeholder="Press 1 for sales, 2 for support."></textarea>
            <label class="rb-switch" style="padding-left:0"><input v-model="menuForm.is_active" type="checkbox"> Active</label>
            <button class="rb-advanced-toggle" type="button" @click="advancedMenu = !advancedMenu">
                {{ advancedMenu ? 'Hide advanced' : 'Advanced' }}
            </button>
            <div v-if="advancedMenu" class="rb-advanced">
                <label>Parent menu</label>
                <select v-model="menuForm.parent_menu_id" class="rb-select">
                    <option value="">None</option>
                    <option v-for="menu in menus" :key="menu.id" :value="String(menu.id)">{{ menu.name }}</option>
                </select>
                <label>Welcome message</label>
                <textarea v-model="menuForm.welcome_message" class="rb-textarea"></textarea>
                <label>Timeout message</label>
                <textarea v-model="menuForm.timeout_message" class="rb-textarea"></textarea>
                <label>Invalid input</label>
                <textarea v-model="menuForm.invalid_input_message" class="rb-textarea"></textarea>
                <label>Assistant after this menu</label>
                <select v-model="menuForm.assistant_id" class="rb-select">
                    <option value="">None</option>
                    <option v-for="row in assistants" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
                </select>
                <label>Transfer number</label>
                <input v-model="menuForm.transfer_number" class="rb-input" type="tel">
                <label>Then go to menu</label>
                <select v-model="menuForm.finish_menu_id" class="rb-select">
                    <option value="">None</option>
                    <option v-for="menu in menus" :key="'f'+menu.id" :value="String(menu.id)">{{ menu.name }}</option>
                </select>
                <label class="rb-switch" style="padding-left:0"><input v-model="menuForm.speak_options" type="checkbox"> Speak “press N for…”</label>
                <label class="rb-switch" style="padding-left:0"><input v-model="menuForm.disconnect_on_finish" type="checkbox"> Hang up when finished</label>
            </div>
            <button class="rb-btn" type="submit">{{ editingMenu ? 'Save menu' : 'Add menu' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showOption" :title="editingOption ? 'Edit option' : 'Add option'" @close="showOption = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveOption">
            <label>Digit</label>
            <input v-model="optionForm.digit" class="rb-input" maxlength="1" required autofocus>
            <label>Label</label>
            <input v-model="optionForm.description" class="rb-input" placeholder="Sales">
            <label>Action</label>
            <select v-model="optionForm.action_type" class="rb-select">
                <option v-for="row in ACTION_TYPES" :key="row.value" :value="row.value">{{ row.label }}</option>
            </select>
            <label>Target</label>
            <select v-model="optionForm.target_id" class="rb-select" required>
                <option disabled value="">Select…</option>
                <option v-for="row in optionTargets()" :key="row.id" :value="String(row.id)">{{ row.label }}</option>
            </select>
            <p v-if="optionForm.action_type === 'number' && !numbers.length" class="rb-muted">Add a Twilio number on this tree first, then pick it here.</p>
            <button class="rb-advanced-toggle" type="button" @click="advancedOption = !advancedOption">
                {{ advancedOption ? 'Hide advanced' : 'Advanced' }}
            </button>
            <div v-if="advancedOption" class="rb-advanced">
                <label>Say this first</label>
                <textarea v-model="optionForm.welcome_message" class="rb-textarea"></textarea>
                <label>Welcome audio</label>
                <select v-model="optionForm.welcome_audio_id" class="rb-select">
                    <option value="">None</option>
                    <option v-for="row in audioFiles" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
                </select>
                <label>Then go to menu</label>
                <select v-model="optionForm.finish_menu_id" class="rb-select">
                    <option value="">None</option>
                    <option v-for="menu in menus" :key="'of'+menu.id" :value="String(menu.id)">{{ menu.name }}</option>
                </select>
                <label>Order</label>
                <input v-model="optionForm.order" class="rb-input" type="number" min="0">
                <label class="rb-switch" style="padding-left:0"><input v-model="optionForm.is_active" type="checkbox"> Active</label>
            </div>
            <button class="rb-btn" type="submit">{{ editingOption ? 'Save option' : 'Add option' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showNumber" title="Bind Twilio number" @close="showNumber = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveNumber">
            <label>Phone number</label>
            <input v-model="numberForm.phone_number" class="rb-input" type="tel" required autofocus placeholder="+17855550100">
            <label>Description</label>
            <input v-model="numberForm.description" class="rb-input" placeholder="Main support line">
            <label class="rb-switch" style="padding-left:0"><input v-model="numberForm.is_active" type="checkbox"> Active</label>
            <button class="rb-btn" type="submit">Add number</button>
        </form>
    </FormModal>
</template>
