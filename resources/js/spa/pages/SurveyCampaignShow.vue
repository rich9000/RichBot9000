<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { api } from '../api/client';
import { asList, contactName, formatPhone, relativeTime } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';

const route = useRoute();
const easy = useEasyModeStore();
const campaign = ref(null);
const contacts = ref([]);
const directory = ref([]);
const responses = ref([]);
const assistants = ref([]);
const error = ref('');
const notice = ref('');
const loading = ref(true);
const sending = ref(false);
const savingSettings = ref(false);
const runningCompletion = ref(false);
const savingStatus = ref(false);
const savingKind = ref(false);
const savingDates = ref(false);
const savingAssistant = ref(false);
const showPromptInfo = ref(false);
const showAssistantInfo = ref(false);
const showStatus = ref(false);
const showKind = ref(false);
const showDates = ref(false);
const showDone = ref(false);
const showTake = ref(false);
const showTakeInfo = ref(false);
const savingTake = ref(false);
const showAssistant = ref(false);
const statusValue = ref('active');
const kindValue = ref('campaign');
const assistantId = ref('');
const assistantPrompt = ref('');
const tab = ref('contacts');
const showAdd = ref(false);
const showSend = ref(false);
const showLink = ref(false);
const showEdit = ref(false);
const sendTarget = ref(null);
const lastLink = ref('');
const selectedResponse = ref(null);
const contactQuery = ref('');

const addForm = reactive({
    contact_ids: [],
    name: '',
    email: '',
    phone: '',
});
const sendForm = reactive({
    email: true,
    sms: false,
    phone: false,
    style: 'casual',
    assistant_id: '',
});
const editForm = reactive({
    name: '',
    description: '',
});
const playbooks = ref([]);
const settingsForm = reactive({
    assistant_id: '',
    prompt: '',
    playbook_id: '',
});
const takeForm = reactive({
    assistant_id: '',
    prompt: '',
    playbook_id: '',
});
const datesForm = reactive({
    start_date: '',
    end_date: '',
});

const surveyId = computed(() => route.params.id);
const campaignId = computed(() => route.params.campaignId);
const counts = computed(() => campaign.value?.status_counts || {});
const callAssistant = computed(() => campaign.value?.survey?.call_assistant || null);
const callAssistants = computed(() => {
    const taking = assistants.value.filter((row) => {
        const names = (row.tools || []).map((tool) => tool.name);
        return names.includes('survey_question_next')
            && names.includes('end_call')
            && !names.includes('survey_create');
    });
    const list = taking.length ? taking : assistants.value;
    const current = callAssistant.value;
    if (current && !list.some((row) => String(row.id) === String(current.id))) {
        return [current, ...list];
    }
    return list;
});
const completionAssistants = computed(() => hookAssistants(campaign.value?.completion_assistant));
const takeAssistants = computed(() => hookAssistants(campaign.value?.take_assistant));

function hookAssistants(current) {
    const rows = [...assistants.value].sort((a, b) => String(a.name || '').localeCompare(String(b.name || '')));
    if (current && !rows.some((row) => String(row.id) === String(current.id))) {
        return [current, ...rows];
    }
    return rows;
}
const directoryShown = computed(() => {
    const needle = contactQuery.value.trim().toLowerCase();
    const rows = directory.value;
    if (!needle) {
        return rows;
    }
    return rows.filter((row) => contactName(row).toLowerCase().includes(needle)
        || String(row.email || '').toLowerCase().includes(needle)
        || String(row.phone || '').toLowerCase().includes(needle));
});

function dateLabel(value) {
    if (!value) {
        return '—';
    }
    return String(value).slice(0, 10);
}

function kindLabel(value) {
    return value === 'oneshot' ? 'one-shot' : 'campaign';
}

async function load() {
    const [c, people, replies, a] = await Promise.all([
        api.get(`/survey-campaigns/${campaignId.value}`),
        api.get(`/survey-campaigns/${campaignId.value}/contacts`),
        api.get(`/survey-campaigns/${campaignId.value}/responses`).catch(() => []),
        api.get('/me/assistants').catch(() => ({ assistants: [] })),
    ]);
    campaign.value = c;
    contacts.value = Array.isArray(people) ? people : [];
    responses.value = Array.isArray(replies) ? replies : [];
    assistants.value = asList(a, ['assistants']);
    easy.setTitle(c.survey?.title || '');
    syncWidgetForms(c);
}

function syncWidgetForms(c) {
    settingsForm.assistant_id = c.completion_assistant?.id ? String(c.completion_assistant.id) : '';
    settingsForm.prompt = c.completion_prompt || c.completion_prompt_resolved || '';
    settingsForm.playbook_id = c.completion_playbook?.id ? String(c.completion_playbook.id) : '';
    takeForm.assistant_id = c.take_assistant?.id ? String(c.take_assistant.id) : '';
    takeForm.prompt = c.take_prompt || c.take_prompt_resolved || '';
    takeForm.playbook_id = c.take_playbook?.id ? String(c.take_playbook.id) : '';
    assistantId.value = String(c.survey?.call_assistant?.id || c.survey?.assistant_id || '');
    assistantPrompt.value = c.survey?.call_prompt || '';
    statusValue.value = c.status || 'active';
    kindValue.value = c.kind || 'campaign';
    datesForm.start_date = dateLabel(c.start_date) === '—' ? '' : dateLabel(c.start_date);
    datesForm.end_date = dateLabel(c.end_date) === '—' ? '' : dateLabel(c.end_date);
}

function campaignPut(extra = {}) {
    const c = campaign.value;
    return api.put(`/survey-campaigns/${campaignId.value}`, {
        name: c.name,
        description: c.description || '',
        kind: c.kind,
        status: c.status,
        start_date: dateLabel(c.start_date) === '—' ? null : dateLabel(c.start_date),
        end_date: dateLabel(c.end_date) === '—' ? null : dateLabel(c.end_date),
        ...extra,
    });
}

async function loadPlaybooks() {
    try {
        const data = await api.get('/admin/playbooks');
        playbooks.value = data.playbooks || [];
    } catch {
        playbooks.value = [];
    }
}

onMounted(async () => {
    try {
        await Promise.all([load(), loadPlaybooks()]);
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        loading.value = false;
    }
});

watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.data?.message || e.message; });
});

function openEdit() {
    error.value = '';
    editForm.name = campaign.value.name || '';
    editForm.description = campaign.value.description || '';
    showEdit.value = true;
}

async function saveCampaign() {
    error.value = '';
    try {
        campaign.value = await campaignPut({
            name: editForm.name,
            description: editForm.description,
        });
        showEdit.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    }
}

function openStatus() {
    error.value = '';
    statusValue.value = campaign.value?.status || 'active';
    showStatus.value = true;
}

async function saveStatus() {
    error.value = '';
    savingStatus.value = true;
    try {
        campaign.value = await campaignPut({ status: statusValue.value });
        showStatus.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        savingStatus.value = false;
    }
}

function openKind() {
    error.value = '';
    kindValue.value = campaign.value?.kind || 'campaign';
    showKind.value = true;
}

async function saveKind() {
    error.value = '';
    savingKind.value = true;
    try {
        campaign.value = await campaignPut({ kind: kindValue.value });
        showKind.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        savingKind.value = false;
    }
}

function openDates() {
    error.value = '';
    datesForm.start_date = dateLabel(campaign.value?.start_date) === '—' ? '' : dateLabel(campaign.value.start_date);
    datesForm.end_date = dateLabel(campaign.value?.end_date) === '—' ? '' : dateLabel(campaign.value.end_date);
    showDates.value = true;
}

async function saveDates() {
    error.value = '';
    savingDates.value = true;
    try {
        campaign.value = await campaignPut({
            start_date: datesForm.start_date || null,
            end_date: datesForm.end_date || null,
        });
        showDates.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        savingDates.value = false;
    }
}

function openAssistant() {
    error.value = '';
    assistantId.value = String(campaign.value?.survey?.call_assistant?.id || campaign.value?.survey?.assistant_id || '');
    assistantPrompt.value = campaign.value?.survey?.call_prompt || '';
    showAssistant.value = true;
}

function closeAssistant() {
    showAssistant.value = false;
    assistantId.value = String(campaign.value?.survey?.call_assistant?.id || campaign.value?.survey?.assistant_id || '');
    assistantPrompt.value = campaign.value?.survey?.call_prompt || '';
}

async function saveAssistant() {
    const survey = campaign.value?.survey;
    if (!survey) {
        return;
    }
    error.value = '';
    savingAssistant.value = true;
    try {
        await api.put(`/surveys/${survey.id}`, {
            title: survey.title,
            description: survey.description || '',
            status: survey.status,
            assistant_id: assistantId.value ? Number(assistantId.value) : null,
            call_prompt: assistantPrompt.value,
        });
        showAssistant.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        savingAssistant.value = false;
    }
}

function openDone() {
    error.value = '';
    settingsForm.assistant_id = campaign.value?.completion_assistant?.id ? String(campaign.value.completion_assistant.id) : '';
    settingsForm.prompt = campaign.value?.completion_prompt || campaign.value?.completion_prompt_resolved || '';
    settingsForm.playbook_id = campaign.value?.completion_playbook?.id ? String(campaign.value.completion_playbook.id) : '';
    showDone.value = true;
}

function closeDone() {
    showDone.value = false;
    syncWidgetForms(campaign.value || {});
}

function openTake() {
    error.value = '';
    takeForm.assistant_id = campaign.value?.take_assistant?.id ? String(campaign.value.take_assistant.id) : '';
    takeForm.prompt = campaign.value?.take_prompt || campaign.value?.take_prompt_resolved || '';
    takeForm.playbook_id = campaign.value?.take_playbook?.id ? String(campaign.value.take_playbook.id) : '';
    showTake.value = true;
}

function closeTake() {
    showTake.value = false;
    syncWidgetForms(campaign.value || {});
}

async function saveTake() {
    error.value = '';
    notice.value = '';
    savingTake.value = true;
    try {
        campaign.value = await campaignPut({
            take_assistant_id: takeForm.assistant_id ? Number(takeForm.assistant_id) : null,
            take_prompt: takeForm.prompt,
            take_playbook_id: takeForm.playbook_id ? Number(takeForm.playbook_id) : null,
        });
        notice.value = 'After each take saved.';
        showTake.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        savingTake.value = false;
    }
}

async function saveSettings() {
    error.value = '';
    notice.value = '';
    savingSettings.value = true;
    try {
        campaign.value = await campaignPut({
            completion_assistant_id: settingsForm.assistant_id ? Number(settingsForm.assistant_id) : null,
            completion_prompt: settingsForm.prompt,
            completion_playbook_id: settingsForm.playbook_id ? Number(settingsForm.playbook_id) : null,
        });
        notice.value = 'After campaign saved.';
        showDone.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        savingSettings.value = false;
    }
}

async function runCompletion() {
    error.value = '';
    notice.value = '';
    runningCompletion.value = true;
    try {
        const data = await api.post(`/survey-campaigns/${campaignId.value}/completion-run`, {});
        if (data.campaign) {
            campaign.value = data.campaign;
        }
        notice.value = data.message || 'Completion assistant ran.';
    } catch (e) {
        error.value = e.data?.message || e.message;
        if (e.data?.campaign) {
            campaign.value = e.data.campaign;
        }
    } finally {
        runningCompletion.value = false;
    }
}

async function openAdd() {
    error.value = '';
    addForm.contact_ids = [];
    addForm.name = '';
    addForm.email = '';
    addForm.phone = '';
    contactQuery.value = '';
    try {
        const data = await api.get('/contacts');
        directory.value = asList(data, ['data', 'contacts']);
    } catch (e) {
        directory.value = [];
        error.value = e.message;
    }
    showAdd.value = true;
}

async function addContacts() {
    error.value = '';
    if (!addForm.contact_ids.length && !addForm.email && !addForm.phone) {
        error.value = 'Pick a contact or enter an email or phone.';
        return;
    }
    try {
        await api.post(`/survey-campaigns/${campaignId.value}/contacts`, {
            contact_ids: addForm.contact_ids,
            name: addForm.name || undefined,
            email: addForm.email || undefined,
            phone: addForm.phone || undefined,
        });
        showAdd.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    }
}

async function removeContact(row) {
    if (!confirm('Remove this contact from the campaign?')) {
        return;
    }
    try {
        await api.del(`/survey-campaigns/${campaignId.value}/contacts/${row.id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

function openSend(row) {
    sendTarget.value = row;
    const channel = row.invite_channel;
    sendForm.email = channel ? channel === 'email' : !!row.email;
    sendForm.sms = channel ? channel === 'sms' : (!row.email && !!row.phone);
    sendForm.phone = channel ? channel === 'phone' : false;
    if (!sendForm.email && !sendForm.sms && !sendForm.phone) {
        sendForm.email = !!row.email;
        sendForm.sms = !row.email && !!row.phone;
    }
    sendForm.style = 'casual';
    sendForm.assistant_id = String(callAssistant.value?.id || '');
    lastLink.value = '';
    showSend.value = true;
}

async function sendNow() {
    error.value = '';
    notice.value = '';
    lastLink.value = '';
    if (!sendForm.email && !sendForm.sms && !sendForm.phone) {
        error.value = 'Choose email, SMS, phone, or a mix.';
        return;
    }
    sending.value = true;
    const messages = [];
    try {
        if (sendForm.email || sendForm.sms) {
            const data = await api.post(
                `/survey-campaigns/${campaignId.value}/contacts/${sendTarget.value.id}/take-link`,
                { email: sendForm.email, sms: sendForm.sms },
            );
            lastLink.value = data.url || '';
            if (data.emailed) {
                messages.push('Email sent.');
            }
            if (data.smsed) {
                messages.push('SMS sent.');
            }
            if (!data.emailed && !data.smsed) {
                messages.push(data.message || 'Web link created.');
            }
        }
        if (sendForm.phone) {
            await api.post(
                `/survey-campaigns/${campaignId.value}/contacts/${sendTarget.value.id}/start-survey`,
                {
                    style: sendForm.style,
                    assistant_id: sendForm.assistant_id ? Number(sendForm.assistant_id) : undefined,
                },
            );
            messages.push('Phone call started.');
        }
        notice.value = messages.join(' ');
        showSend.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.message || e.data?.error || e.message;
        if (e.data?.url) {
            lastLink.value = e.data.url;
            showLink.value = true;
        }
    } finally {
        sending.value = false;
    }
}

async function copyLink(row) {
    error.value = '';
    notice.value = '';
    try {
        const data = await api.post(
            `/survey-campaigns/${campaignId.value}/contacts/${row.id}/take-link`,
            { email: false },
        );
        lastLink.value = data.url;
        showLink.value = true;
        try {
            await navigator.clipboard.writeText(data.url);
            notice.value = 'One-time web link copied.';
        } catch {
            notice.value = 'One-time web link ready to copy.';
        }
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

function openResponse(row) {
    selectedResponse.value = row;
    tab.value = 'results';
}

function openContactResult(row) {
    const match = responses.value.find((item) => item.id === row.response_id)
        || responses.value.find((item) => item.email === row.email && row.email)
        || responses.value.find((item) => item.contact_name === row.name);
    if (match) {
        openResponse(match);
        return;
    }
    tab.value = 'results';
}

function formatAnswer(answer) {
    if (answer?.answer_data != null && answer.answer_data !== '') {
        return Array.isArray(answer.answer_data) ? answer.answer_data.join(', ') : String(answer.answer_data);
    }
    return answer?.answer_text || '—';
}
</script>

<template>
    <div class="rb-header">
        <div>
            <p class="rb-muted" style="margin:0 0 0.35rem">
                <RouterLink to="/surveys">Surveys</RouterLink>
                ·
                <RouterLink :to="'/surveys/' + surveyId">{{ campaign?.survey?.title || 'Survey' }}</RouterLink>
            </p>
            <h1>{{ campaign?.name || 'Campaign' }}</h1>
            <p class="rb-muted">{{ campaign?.description || 'Add contacts, send this survey, and review results here.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn" type="button" :disabled="!campaign" @click="openAdd">Add contacts</button>
            <button class="rb-btn ghost" type="button" :disabled="!campaign" @click="openEdit">Edit</button>
        </div>
    </div>
    <p v-if="error && !showAdd && !showSend && !showEdit && !showPromptInfo && !showAssistantInfo && !showStatus && !showKind && !showDates && !showDone && !showTake && !showTakeInfo && !showAssistant" class="rb-error">{{ error }}</p>
    <div v-if="notice" class="rb-notice">{{ notice }}</div>
    <LoadingState v-if="loading" label="Loading campaign…" />

    <template v-if="campaign && !loading">
        <div class="rb-stats">
            <RouterLink class="rb-stat" :to="'/surveys/' + surveyId">
                <span class="rb-muted">Survey</span>
                <strong class="rb-stat-name">{{ campaign.survey?.title || 'Survey' }}</strong>
            </RouterLink>
            <button class="rb-stat" type="button" @click="openKind">
                <span class="rb-muted">Type</span>
                <strong><span class="rb-pill">{{ kindLabel(campaign.kind) }}</span></strong>
            </button>
            <button class="rb-stat" type="button" @click="openStatus">
                <span class="rb-muted">Status</span>
                <strong><span class="rb-pill" :class="campaign.status === 'active' ? 'ok' : ''">{{ campaign.status }}</span></strong>
                <span v-if="campaign.status_warning" class="rb-muted">{{ campaign.status_warning }}</span>
            </button>
            <button class="rb-stat" type="button" @click="openDates">
                <span class="rb-muted">Start</span>
                <strong>{{ dateLabel(campaign.start_date) }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openDates">
                <span class="rb-muted">End</span>
                <strong>{{ dateLabel(campaign.end_date) }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'contacts'">
                <span class="rb-muted">Contacts</span>
                <strong>{{ campaign.survey_contacts_count ?? contacts.length }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'results'">
                <span class="rb-muted">Completed</span>
                <strong>{{ counts.completed || 0 }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'results'">
                <span class="rb-muted">Responses</span>
                <strong>{{ campaign.responses_count ?? responses.length }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openAssistant">
                <span class="rb-muted">Phone assistant</span>
                <strong class="rb-stat-name">{{ callAssistant?.name || 'Not set' }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openTake">
                <span class="rb-muted">After each take</span>
                <strong class="rb-stat-name">{{ campaign.take_assistant?.name || 'Not set' }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openDone">
                <span class="rb-muted">After campaign</span>
                <strong class="rb-stat-name">{{ campaign.completion_assistant?.name || 'Not set' }}</strong>
            </button>
        </div>

        <div class="rb-tabs">
            <button class="rb-tab" :class="{ on: tab === 'contacts' }" type="button" @click="tab = 'contacts'">Contacts</button>
            <button class="rb-tab" :class="{ on: tab === 'results' }" type="button" @click="tab = 'results'">Results</button>
        </div>

        <div v-if="tab === 'contacts'" class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head">
                <h2>Campaign contacts</h2>
                <button class="rb-btn sm" type="button" @click="openAdd">Add contacts</button>
            </div>
            <p class="rb-muted">{{ campaign.kind === 'oneshot' ? 'A one-shot is usually a single recipient. Send a web link, SMS, or start a phone call from a row. Answers are shared.' : 'Add people, then email, text, or call. All three continue the same take.' }}</p>
            <table class="rb-table">
                <thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Status</th><th>Sent</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="row in contacts" :key="row.id">
                        <td>{{ row.name }}</td>
                        <td>{{ row.email || '—' }}</td>
                        <td class="rb-nowrap">{{ formatPhone(row.phone) || '—' }}</td>
                        <td><span class="rb-pill" :class="row.status === 'completed' ? 'ok' : (row.status === 'in_progress' ? 'warn' : '')">{{ row.status }}</span></td>
                        <td class="rb-nowrap">{{ row.sent_at ? relativeTime(row.sent_at) : '—' }}</td>
                        <td class="rb-row-actions">
                            <button class="rb-btn sm" type="button" @click="openSend(row)">Send</button>
                            <button class="rb-btn sm ghost" type="button" @click="copyLink(row)">Web link</button>
                            <button v-if="row.response_id || row.status === 'completed'" class="rb-btn sm ghost" type="button" @click="openContactResult(row)">Results</button>
                            <button class="rb-btn sm danger" type="button" @click="removeContact(row)">Remove</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!contacts.length" class="rb-empty">No contacts on this campaign yet. Add some to send this survey.</p>
        </div>

        <div v-else-if="tab === 'results'" class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head"><h2>Results</h2></div>
            <p class="rb-muted">Completed and in-progress takes for this campaign.</p>
            <table class="rb-table">
                <thead><tr><th>Contact</th><th>Started</th><th>Completed</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="row in responses" :key="row.id">
                        <td>{{ row.contact_name || row.email || formatPhone(row.phone) }}</td>
                        <td class="rb-nowrap">{{ relativeTime(row.started_at) }}</td>
                        <td class="rb-nowrap">{{ relativeTime(row.completed_at) }}</td>
                        <td><button class="rb-btn sm ghost" type="button" @click="openResponse(row)">View</button></td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!responses.length" class="rb-empty">No responses yet. Send the survey from the Contacts tab.</p>
        </div>
    </template>

    <FormModal v-if="showStatus" title="Campaign status" @close="showStatus = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveStatus">
            <label>Status</label>
            <select v-model="statusValue" class="rb-select" autofocus>
                <option value="pending">pending</option>
                <option value="active">active</option>
                <option value="completed">completed</option>
            </select>
            <button class="rb-btn" type="submit" :disabled="savingStatus">{{ savingStatus ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showKind" title="Campaign type" @close="showKind = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveKind">
            <label>Type</label>
            <select v-model="kindValue" class="rb-select" autofocus>
                <option value="campaign">Campaign — many contacts, then send</option>
                <option value="oneshot">One-shot — single recipient</option>
            </select>
            <button class="rb-btn" type="submit" :disabled="savingKind">{{ savingKind ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showDates" title="Campaign dates" @close="showDates = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveDates">
            <label>Start</label>
            <input v-model="datesForm.start_date" class="rb-input" type="date" autofocus>
            <label>End</label>
            <input v-model="datesForm.end_date" class="rb-input" type="date">
            <button class="rb-btn" type="submit" :disabled="savingDates">{{ savingDates ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showAssistant" title="Phone call assistant" @close="closeAssistant">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <div class="rb-card-head" style="padding:0;margin:0 0 0.6rem">
            <p class="rb-muted" style="margin:0">This is the survey’s outbound call assistant. Changing it here updates the survey for every campaign.</p>
            <button class="rb-btn sm ghost" type="button" @click="showAssistantInfo = true">Info</button>
        </div>
        <form class="rb-form-compact" @submit.prevent="saveAssistant">
            <label>Assistant</label>
            <select v-model="assistantId" class="rb-select" :disabled="savingAssistant || !callAssistants.length">
                <option v-if="!callAssistants.length" value="">No survey assistants available</option>
                <option v-for="row in callAssistants" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <label>Survey Prompt Text <span class="rb-muted">(optional)</span></label>
            <textarea v-model="assistantPrompt" class="rb-textarea" rows="5" placeholder="Optional extra instructions for the phone call"></textarea>
            <button class="rb-btn" type="submit" :disabled="savingAssistant || !callAssistants.length">{{ savingAssistant ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showAssistantInfo" title="Phone call prompt" @close="showAssistantInfo = false">
        <p>The assistant you pick talks on outbound survey calls. Survey prompt text is optional extra instructions for that call — added on top of the usual soft identity check and survey tools.</p>
        <p class="rb-muted">This lives on the survey, so every campaign for this survey uses it. You can still pick a different assistant when you send one call.</p>
        <button class="rb-btn" type="button" @click="showAssistantInfo = false">Close</button>
    </FormModal>

    <FormModal v-if="showTake" title="After each take" @close="closeTake">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <div class="rb-card-head" style="padding:0;margin:0 0 0.6rem">
            <p class="rb-muted" style="margin:0">When one person finishes this campaign’s survey, run this assistant with their answers. Save here to override the survey default for this campaign only.</p>
            <button class="rb-btn sm ghost" type="button" @click="showTakeInfo = true">Info</button>
        </div>
        <form class="rb-form-compact" @submit.prevent="saveTake">
            <p v-if="campaign?.take_inherited" class="rb-muted">Using the survey After each take default. Save here to override this campaign only.</p>
            <label>Assistant</label>
            <select v-model="takeForm.assistant_id" class="rb-select">
                <option value="">None — do not run anything</option>
                <option v-for="row in takeAssistants" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <label>Survey Prompt Text</label>
            <textarea v-model="takeForm.prompt" class="rb-textarea" rows="5" placeholder="Survey prompt text"></textarea>
            <label>Playbook <span class="rb-muted">(optional)</span></label>
            <select v-model="takeForm.playbook_id" class="rb-select">
                <option value="">Use the survey default</option>
                <option v-for="row in playbooks" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <button class="rb-btn" type="submit" :disabled="savingTake">{{ savingTake ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showTakeInfo" title="After each take" @close="showTakeInfo = false">
        <p>Each time a person finishes this campaign — phone or web — RichBot starts a conversation with the assistant you pick. It sends your survey prompt text plus that one person's answers.</p>
        <p class="rb-muted">This runs per person, not when the whole campaign is done. New campaigns copy the survey After each take default; this popup overrides one campaign.</p>
        <p><strong>Examples</strong></p>
        <ul class="rb-help-list">
            <li>Email me this person's answers.</li>
            <li>If they said they want pizza, add a note on their contact.</li>
            <li>Thank them in a short recap and flag anything incomplete.</li>
        </ul>
        <button class="rb-btn" type="button" @click="showTakeInfo = false">Close</button>
    </FormModal>

    <FormModal v-if="showDone" title="After campaign" @close="closeDone">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <div class="rb-card-head" style="padding:0;margin:0 0 0.6rem">
            <p class="rb-muted" style="margin:0">When every contact on this campaign has finished, run this assistant with the results. Save here to override the survey default for this campaign only.</p>
            <button class="rb-btn sm ghost" type="button" @click="showPromptInfo = true">Info</button>
        </div>
        <form class="rb-form-compact" @submit.prevent="saveSettings">
            <p v-if="campaign?.completion_inherited" class="rb-muted">Using the survey After campaign default. Save here to override this campaign only.</p>
            <label>Assistant</label>
            <select v-model="settingsForm.assistant_id" class="rb-select">
                <option value="">None — do not run anything</option>
                <option v-for="row in completionAssistants" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <label>Survey Prompt Text</label>
            <textarea v-model="settingsForm.prompt" class="rb-textarea" rows="5" placeholder="Survey prompt text"></textarea>
            <label>Playbook <span class="rb-muted">(optional)</span></label>
            <select v-model="settingsForm.playbook_id" class="rb-select">
                <option value="">Use the survey default</option>
                <option v-for="row in playbooks" :key="'c'+row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <div class="rb-row-actions">
                <button class="rb-btn" type="submit" :disabled="savingSettings">{{ savingSettings ? 'Saving…' : 'Save' }}</button>
                <button class="rb-btn ghost" type="button" :disabled="runningCompletion || !settingsForm.assistant_id" @click="runCompletion">{{ runningCompletion ? 'Running…' : 'Run now' }}</button>
            </div>
        </form>
        <p v-if="campaign?.completion_run_at" class="rb-ok" style="margin-top:0.85rem">
            Last ran {{ relativeTime(campaign.completion_run_at) }}.
            <RouterLink v-if="campaign.completion_conversation_id" :to="'/chat?conversation=' + campaign.completion_conversation_id">Open conversation</RouterLink>
        </p>
        <p v-else-if="campaign?.completion_ready && !campaign.completion_finished" class="rb-muted" style="margin-top:0.85rem">Waiting until every contact on this campaign has completed.</p>
        <p v-else-if="campaign?.completion_ready" class="rb-muted" style="margin-top:0.85rem">Ready to run when the last contact finishes.</p>
        <p v-if="campaign?.completion_error" class="rb-error" style="margin-top:0.5rem">{{ campaign.completion_error }}</p>
    </FormModal>

    <FormModal v-if="showPromptInfo" title="After campaign" @close="showPromptInfo = false">
        <p>When every contact has finished this campaign — or you mark it completed — RichBot starts one conversation with the assistant you pick. It sends your survey prompt text plus the results: who answered, what they said, and who owns the campaign.</p>
        <p class="rb-muted">That assistant can then email you, summarize, or use whatever tools it already has. It runs once. Use Run now to test with the current answers. New campaigns copy the survey After campaign default; this popup overrides one campaign.</p>
        <p><strong>Examples</strong></p>
        <ul class="rb-help-list">
            <li>Summarize the answers and email me the consensus.</li>
            <li>Email me who wants pizza and who wants tacos.</li>
            <li>Write a short recap and list anyone who did not finish.</li>
        </ul>
        <button class="rb-btn" type="button" @click="showPromptInfo = false">Close</button>
    </FormModal>

    <FormModal v-if="showEdit" title="Edit campaign" @close="showEdit = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveCampaign">
            <input v-model="editForm.name" class="rb-input" placeholder="Campaign name" required autofocus>
            <textarea v-model="editForm.description" class="rb-textarea" placeholder="Description"></textarea>
            <button class="rb-btn" type="submit">Save</button>
        </form>
    </FormModal>

    <FormModal v-if="showAdd" title="Add contacts" @close="showAdd = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="addContacts">
            <p class="rb-muted">Pick existing contacts and/or add someone new.</p>
            <input v-model="contactQuery" class="rb-input" placeholder="Search contacts…">
            <div class="rb-check-list">
                <label v-for="row in directoryShown" :key="row.id" class="rb-switch">
                    <input v-model="addForm.contact_ids" type="checkbox" :value="row.id">
                    {{ contactName(row) }}
                    <span class="rb-muted">{{ row.email || formatPhone(row.phone) || '' }}</span>
                </label>
                <p v-if="!directoryShown.length" class="rb-empty">{{ contactQuery ? 'No contacts match.' : 'No saved contacts. Enter someone below.' }}</p>
            </div>
            <p class="rb-muted">Or add someone new</p>
            <input v-model="addForm.name" class="rb-input" placeholder="Name">
            <input v-model="addForm.email" class="rb-input" type="email" placeholder="Email">
            <input v-model="addForm.phone" class="rb-input" placeholder="Phone">
            <button class="rb-btn" type="submit">Add to campaign</button>
        </form>
    </FormModal>

    <FormModal v-if="showSend" :title="'Send survey to ' + (sendTarget?.name || '')" @close="showSend = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <p class="rb-muted">Pick the first outreach. Email and SMS use the same unique web page. Phone starts the survey call. Answers are shared across all three.</p>
        <label class="rb-switch"><input v-model="sendForm.email" type="checkbox" :disabled="!sendTarget?.email"> Email web link {{ sendTarget?.email ? '' : '(no email)' }}</label>
        <label class="rb-switch"><input v-model="sendForm.sms" type="checkbox" :disabled="!sendTarget?.phone"> SMS web link {{ sendTarget?.phone ? '' : '(no phone)' }}</label>
        <label class="rb-switch"><input v-model="sendForm.phone" type="checkbox" :disabled="!sendTarget?.phone"> Phone call {{ sendTarget?.phone ? '' : '(no phone)' }}</label>
        <select v-if="sendForm.phone" v-model="sendForm.style" class="rb-select">
            <option value="casual">Casual call</option>
            <option value="formal">Formal call</option>
        </select>
        <template v-if="sendForm.phone">
            <label>Phone assistant</label>
            <select v-model="sendForm.assistant_id" class="rb-select">
                <option v-for="row in callAssistants" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <p class="rb-muted">Outbound calls skip the gatekeeper. Change the default on the survey page.</p>
        </template>
        <button class="rb-btn" type="button" :disabled="sending" @click="sendNow">{{ sending ? 'Sending…' : 'Send' }}</button>
    </FormModal>

    <FormModal v-if="showLink" title="Unique survey link" @close="showLink = false">
        <p class="rb-muted">This URL is tied to one contact and is not guessable from the campaign id.</p>
        <textarea class="rb-textarea" readonly :value="lastLink"></textarea>
        <p v-if="notice" class="rb-ok">{{ notice }}</p>
    </FormModal>

    <FormModal v-if="selectedResponse" title="Response" @close="selectedResponse = null">
        <p class="rb-muted">{{ selectedResponse.contact_name }} · {{ relativeTime(selectedResponse.completed_at || selectedResponse.started_at) }}</p>
        <div v-for="answer in selectedResponse.answers" :key="answer.id" style="margin:0.75rem 0">
            <div class="rb-muted">{{ answer.question_text }}</div>
            <div>{{ formatAnswer(answer) }}</div>
        </div>
        <p v-if="!selectedResponse.answers?.length" class="rb-empty">No answers stored.</p>
    </FormModal>
</template>
