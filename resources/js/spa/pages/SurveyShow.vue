<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { asList, contactName, formatPhone } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';
import { showIfLabel } from '../surveySkip';

const QUESTION_TYPES = [
    { value: 'text', label: 'Short text' },
    { value: 'paragraph', label: 'Long text' },
    { value: 'single_choice', label: 'Single choice' },
    { value: 'multiple_choice', label: 'Multiple choice' },
    { value: 'boolean', label: 'Yes / No' },
    { value: 'rating', label: 'Rating' },
    { value: 'date', label: 'Date' },
    { value: 'discussion', label: 'Discussion — keep talking until they are done' },
    { value: 'repeatable', label: 'Repeatable — loop until they have no more' },
];

const route = useRoute();
const router = useRouter();
const easy = useEasyModeStore();
const survey = ref(null);
const campaigns = ref([]);
const assistants = ref([]);
const assistantId = ref('');
const savingAssistant = ref(false);
const error = ref('');
const loading = ref(true);
const tab = ref('questions');
const showEdit = ref(false);
const showQuestion = ref(false);
const showCampaign = ref(false);
const showOneshot = ref(false);
const showAssistant = ref(false);
const showAssistantInfo = ref(false);
const assistantPrompt = ref('');
const showTake = ref(false);
const showTakeInfo = ref(false);
const savingTake = ref(false);
const showAfterCampaign = ref(false);
const showAfterCampaignInfo = ref(false);
const savingAfterCampaign = ref(false);
const showStatus = ref(false);
const savingStatus = ref(false);
const statusValue = ref('draft');
const sendingOneshot = ref(false);
const directory = ref([]);
const contactQuery = ref('');
const oneshotResult = ref(null);
const editingQuestion = ref(null);

const editForm = reactive({ title: '', description: '', status: 'draft' });
const questionForm = reactive({
    question_text: '',
    question_type: 'text',
    required: true,
    options_text: '',
    rating_min: 1,
    rating_max: 5,
    show_if_question_id: '',
    show_if_answer: '',
});
const campaignForm = reactive({
    name: '',
    description: '',
    kind: 'campaign',
    status: 'active',
    start_date: '',
    end_date: '',
});
const oneshotForm = reactive({
    contact_id: '',
    name: '',
    email: '',
    phone: '',
    send_email: true,
});
const playbooks = ref([]);
const takeForm = reactive({
    assistant_id: '',
    prompt: '',
    playbook_id: '',
});
const afterCampaignForm = reactive({
    assistant_id: '',
    prompt: '',
    playbook_id: '',
});

const needsOptions = computed(() => ['single_choice', 'multiple_choice'].includes(questionForm.question_type));
const isRating = computed(() => questionForm.question_type === 'rating');
const isInterview = computed(() => ['discussion', 'repeatable'].includes(questionForm.question_type));
const showIfParents = computed(() => {
    const rows = survey.value?.questions || [];
    const currentId = editingQuestion.value?.id;
    const currentOrder = editingQuestion.value?.order;
    return rows.filter((row) => {
        if (currentId && Number(row.id) === Number(currentId)) {
            return false;
        }
        if (currentOrder != null) {
            return Number(row.order) < Number(currentOrder);
        }
        return true;
    });
});
const showIfParent = computed(() => showIfParents.value.find((row) => String(row.id) === String(questionForm.show_if_question_id)) || null);
const showIfChoices = computed(() => {
    const parent = showIfParent.value;
    if (!parent) {
        return [];
    }
    if (parent.question_type === 'boolean') {
        return ['Yes', 'No'];
    }
    if (['single_choice', 'multiple_choice'].includes(parent.question_type) && Array.isArray(parent.options)) {
        return parent.options.filter(Boolean);
    }
    if (parent.question_type === 'rating') {
        const min = Number(parent.options?.min ?? 1);
        const max = Number(parent.options?.max ?? 5);
        const out = [];
        for (let n = min; n <= max; n += 1) {
            out.push(String(n));
        }
        return out;
    }
    return [];
});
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
const canOneshot = computed(() => (survey.value?.questions?.length || 0) > 0);
const callAssistants = computed(() => {
    const taking = assistants.value.filter((row) => {
        const names = (row.tools || []).map((tool) => tool.name);
        return names.includes('survey_question_next')
            && names.includes('end_call')
            && !names.includes('survey_create');
    });
    const list = taking.length ? taking : assistants.value;
    const current = survey.value?.call_assistant;
    if (current && !list.some((row) => String(row.id) === String(current.id))) {
        return [current, ...list];
    }
    return list;
});
const takeAssistants = computed(() => hookAssistants(survey.value?.take_assistant));
const completionAssistants = computed(() => hookAssistants(survey.value?.completion_assistant));

function hookAssistants(current) {
    const rows = [...assistants.value].sort((a, b) => String(a.name || '').localeCompare(String(b.name || '')));
    if (current && !rows.some((row) => String(row.id) === String(current.id))) {
        return [current, ...rows];
    }
    return rows;
}

watch(() => questionForm.show_if_question_id, (next) => {
    if (!next) {
        questionForm.show_if_answer = '';
        return;
    }
    if (showIfChoices.value.length && !showIfChoices.value.includes(questionForm.show_if_answer)) {
        questionForm.show_if_answer = showIfChoices.value[0] || '';
    }
});

async function loadAssistants() {
    try {
        const a = await api.get('/me/assistants?picker=1');
        assistants.value = asList(a, ['assistants']);
    } catch {
        assistants.value = [];
    }
}

async function load() {
    const [s, c] = await Promise.all([
        api.get(`/surveys/${route.params.id}`),
        api.get(`/surveys/${route.params.id}/campaigns`),
    ]);
    survey.value = s;
    campaigns.value = Array.isArray(c) ? c : [];
    loadAssistants();
    assistantId.value = String(s.call_assistant?.id || s.assistant_id || '');
    assistantPrompt.value = s.call_prompt || '';
    takeForm.assistant_id = s.take_assistant?.id ? String(s.take_assistant.id) : '';
    takeForm.prompt = s.take_prompt || '';
    takeForm.playbook_id = s.take_playbook?.id ? String(s.take_playbook.id) : '';
    afterCampaignForm.assistant_id = s.completion_assistant?.id ? String(s.completion_assistant.id) : '';
    afterCampaignForm.prompt = s.completion_prompt || '';
    afterCampaignForm.playbook_id = s.completion_playbook?.id ? String(s.completion_playbook.id) : '';
    easy.setTitle(s.title || '');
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

function openEdit() {
    editForm.title = survey.value.title;
    editForm.description = survey.value.description || '';
    editForm.status = survey.value.status || 'draft';
    showEdit.value = true;
}

async function saveSurvey() {
    error.value = '';
    try {
        survey.value = await api.put(`/surveys/${survey.value.id}`, {
            ...editForm,
            assistant_id: assistantId.value ? Number(assistantId.value) : null,
        });
        assistantId.value = String(survey.value.call_assistant?.id || survey.value.assistant_id || '');
        showEdit.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    }
}

async function saveAssistant() {
    if (!survey.value) {
        return;
    }
    error.value = '';
    savingAssistant.value = true;
    try {
        survey.value = await api.put(`/surveys/${survey.value.id}`, {
            title: survey.value.title,
            description: survey.value.description || '',
            status: survey.value.status,
            assistant_id: assistantId.value ? Number(assistantId.value) : null,
            call_prompt: assistantPrompt.value,
        });
        await load();
        showAssistant.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        savingAssistant.value = false;
    }
}

function openAssistant() {
    assistantId.value = String(survey.value?.call_assistant?.id || survey.value?.assistant_id || '');
    assistantPrompt.value = survey.value?.call_prompt || '';
    showAssistant.value = true;
}

function closeAssistant() {
    showAssistant.value = false;
    assistantId.value = String(survey.value?.call_assistant?.id || survey.value?.assistant_id || '');
    assistantPrompt.value = survey.value?.call_prompt || '';
}

function openTake() {
    takeForm.assistant_id = survey.value?.take_assistant?.id ? String(survey.value.take_assistant.id) : '';
    takeForm.prompt = survey.value?.take_prompt || '';
    takeForm.playbook_id = survey.value?.take_playbook?.id ? String(survey.value.take_playbook.id) : '';
    showTake.value = true;
}

function closeTake() {
    showTake.value = false;
    takeForm.assistant_id = survey.value?.take_assistant?.id ? String(survey.value.take_assistant.id) : '';
    takeForm.prompt = survey.value?.take_prompt || '';
    takeForm.playbook_id = survey.value?.take_playbook?.id ? String(survey.value.take_playbook.id) : '';
}

async function saveTake() {
    if (!survey.value) {
        return;
    }
    error.value = '';
    savingTake.value = true;
    try {
        survey.value = await api.put(`/surveys/${survey.value.id}`, {
            title: survey.value.title,
            description: survey.value.description || '',
            status: survey.value.status,
            take_assistant_id: takeForm.assistant_id ? Number(takeForm.assistant_id) : null,
            take_prompt: takeForm.prompt,
            take_playbook_id: takeForm.playbook_id ? Number(takeForm.playbook_id) : null,
        });
        await load();
        showTake.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        savingTake.value = false;
    }
}

function openAfterCampaign() {
    afterCampaignForm.assistant_id = survey.value?.completion_assistant?.id ? String(survey.value.completion_assistant.id) : '';
    afterCampaignForm.prompt = survey.value?.completion_prompt || '';
    afterCampaignForm.playbook_id = survey.value?.completion_playbook?.id ? String(survey.value.completion_playbook.id) : '';
    showAfterCampaign.value = true;
}

function closeAfterCampaign() {
    showAfterCampaign.value = false;
    afterCampaignForm.assistant_id = survey.value?.completion_assistant?.id ? String(survey.value.completion_assistant.id) : '';
    afterCampaignForm.prompt = survey.value?.completion_prompt || '';
    afterCampaignForm.playbook_id = survey.value?.completion_playbook?.id ? String(survey.value.completion_playbook.id) : '';
}

async function saveAfterCampaign() {
    if (!survey.value) {
        return;
    }
    error.value = '';
    savingAfterCampaign.value = true;
    try {
        survey.value = await api.put(`/surveys/${survey.value.id}`, {
            title: survey.value.title,
            description: survey.value.description || '',
            status: survey.value.status,
            completion_assistant_id: afterCampaignForm.assistant_id ? Number(afterCampaignForm.assistant_id) : null,
            completion_prompt: afterCampaignForm.prompt,
            completion_playbook_id: afterCampaignForm.playbook_id ? Number(afterCampaignForm.playbook_id) : null,
        });
        await load();
        showAfterCampaign.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        savingAfterCampaign.value = false;
    }
}

function openStatus() {
    statusValue.value = survey.value?.status || 'draft';
    showStatus.value = true;
}

async function saveStatus() {
    if (!survey.value) {
        return;
    }
    error.value = '';
    savingStatus.value = true;
    try {
        survey.value = await api.put(`/surveys/${survey.value.id}`, {
            title: survey.value.title,
            description: survey.value.description || '',
            status: statusValue.value,
        });
        await load();
        showStatus.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        savingStatus.value = false;
    }
}

async function publishSurvey() {
    error.value = '';
    try {
        survey.value = await api.put(`/surveys/${survey.value.id}`, {
            title: survey.value.title,
            description: survey.value.description || '',
            status: 'active',
        });
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    }
}

async function removeSurvey() {
    if (!confirm('Delete this survey and its campaigns?')) {
        return;
    }
    try {
        await api.del(`/surveys/${survey.value.id}`);
        router.push('/surveys');
    } catch (e) {
        error.value = e.message;
    }
}

function resetQuestion() {
    questionForm.question_text = '';
    questionForm.question_type = 'text';
    questionForm.required = true;
    questionForm.options_text = '';
    questionForm.rating_min = 1;
    questionForm.rating_max = 5;
    questionForm.show_if_question_id = '';
    questionForm.show_if_answer = '';
    editingQuestion.value = null;
}

function openNewQuestion() {
    resetQuestion();
    showQuestion.value = true;
}

function openEditQuestion(row) {
    editingQuestion.value = row;
    questionForm.question_text = row.question_text;
    questionForm.question_type = row.question_type;
    questionForm.required = !!row.required;
    if (row.question_type === 'rating') {
        questionForm.rating_min = row.options?.min ?? 1;
        questionForm.rating_max = row.options?.max ?? 5;
        questionForm.options_text = '';
    } else if (['discussion', 'repeatable'].includes(row.question_type)) {
        const probes = Array.isArray(row.options?.probes) ? row.options.probes : (Array.isArray(row.options) ? row.options : []);
        questionForm.options_text = probes.filter(Boolean).join('\n');
    } else {
        questionForm.options_text = Array.isArray(row.options) ? row.options.join('\n') : '';
    }
    questionForm.show_if_question_id = row.show_if_question_id ? String(row.show_if_question_id) : '';
    questionForm.show_if_answer = row.show_if_answer || '';
    showQuestion.value = true;
}

function questionPayload() {
    let options = null;
    if (needsOptions.value) {
        options = questionForm.options_text.split('\n').map((line) => line.trim()).filter(Boolean);
    } else if (isInterview.value) {
        const probes = questionForm.options_text.split('\n').map((line) => line.trim()).filter(Boolean);
        options = probes.length ? { probes } : null;
    } else if (isRating.value) {
        options = { min: Number(questionForm.rating_min) || 1, max: Number(questionForm.rating_max) || 5 };
    }
    return {
        question_text: questionForm.question_text,
        question_type: questionForm.question_type,
        required: questionForm.required,
        options,
        show_if_question_id: questionForm.show_if_question_id || null,
        show_if_answer: questionForm.show_if_question_id ? questionForm.show_if_answer : null,
    };
}

async function saveQuestion() {
    error.value = '';
    if (questionForm.show_if_question_id && !String(questionForm.show_if_answer || '').trim()) {
        error.value = 'Pick the answer that should unlock this follow-up.';
        return;
    }
    try {
        if (editingQuestion.value) {
            await api.put(`/surveys/${survey.value.id}/questions/${editingQuestion.value.id}`, questionPayload());
        } else {
            await api.post(`/surveys/${survey.value.id}/questions`, questionPayload());
        }
        showQuestion.value = false;
        resetQuestion();
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    }
}

async function removeQuestion(row) {
    if (!confirm('Delete this question?')) {
        return;
    }
    try {
        await api.del(`/surveys/${survey.value.id}/questions/${row.id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

async function moveQuestion(row, dir) {
    const list = [...(survey.value.questions || [])];
    const idx = list.findIndex((q) => q.id === row.id);
    const next = idx + dir;
    if (idx < 0 || next < 0 || next >= list.length) {
        return;
    }
    const swap = list[next];
    list[next] = list[idx];
    list[idx] = swap;
    try {
        await api.post(`/surveys/${survey.value.id}/questions/reorder`, {
            questions: list.map((q, i) => ({ id: q.id, order: i + 1 })),
        });
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

function typeLabel(value) {
    return QUESTION_TYPES.find((t) => t.value === value)?.label || value;
}

function followUpLabel(row) {
    return showIfLabel(row, survey.value?.questions || []);
}

async function createCampaign() {
    error.value = '';
    try {
        const created = await api.post(`/surveys/${survey.value.id}/campaigns`, {
            name: campaignForm.name,
            description: campaignForm.description,
            kind: campaignForm.kind,
            status: campaignForm.status,
            start_date: campaignForm.start_date || null,
            end_date: campaignForm.end_date || null,
        });
        showCampaign.value = false;
        campaignForm.name = '';
        campaignForm.description = '';
        campaignForm.kind = 'campaign';
        campaignForm.status = 'active';
        campaignForm.start_date = '';
        campaignForm.end_date = '';
        router.push(`/surveys/${survey.value.id}/campaigns/${created.id}`);
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    }
}

async function removeCampaign(row) {
    if (!confirm('Delete this campaign?')) {
        return;
    }
    try {
        await api.del(`/survey-campaigns/${row.id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

async function openOneshot() {
    error.value = '';
    oneshotResult.value = null;
    oneshotForm.contact_id = '';
    oneshotForm.name = '';
    oneshotForm.email = '';
    oneshotForm.phone = '';
    oneshotForm.send_email = true;
    contactQuery.value = '';
    try {
        const data = await api.get('/contacts');
        directory.value = asList(data, ['data', 'contacts']);
    } catch (e) {
        directory.value = [];
        error.value = e.message;
    }
    showOneshot.value = true;
}

function pickContact(row) {
    oneshotForm.contact_id = String(row.id);
    oneshotForm.name = contactName(row) === 'Unnamed contact' ? '' : contactName(row);
    oneshotForm.email = row.email || '';
    oneshotForm.phone = row.phone || '';
}

async function copyOneshotLink() {
    if (!oneshotResult.value?.url) {
        return;
    }
    try {
        await navigator.clipboard.writeText(oneshotResult.value.url);
    } catch {
        // leave the field for manual copy
    }
}

async function sendOneshot() {
    error.value = '';
    if (!oneshotForm.contact_id && !oneshotForm.email && !oneshotForm.phone) {
        error.value = 'Pick a contact or enter an email or phone.';
        return;
    }
    sendingOneshot.value = true;
    try {
        oneshotResult.value = await api.post(`/surveys/${survey.value.id}/oneshot`, {
            contact_id: oneshotForm.contact_id || null,
            name: oneshotForm.name || null,
            email: oneshotForm.email || null,
            phone: oneshotForm.phone || null,
            send_email: oneshotForm.send_email,
        });
        await load();
        tab.value = 'campaigns';
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        sendingOneshot.value = false;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/surveys">Surveys</RouterLink>
            <h1>{{ survey?.title || 'Survey' }}</h1>
            <p class="rb-muted">{{ survey?.description || 'Questions, campaigns, web form, and phone calls.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn" type="button" :disabled="!survey || !canOneshot" @click="openOneshot">One-shot send</button>
            <button v-if="survey?.status === 'draft'" class="rb-btn ghost" type="button" @click="publishSurvey">Publish</button>
            <button class="rb-btn ghost" type="button" :disabled="!survey" @click="openEdit">Edit</button>
            <button class="rb-btn danger" type="button" :disabled="!survey" @click="removeSurvey">Delete</button>
        </div>
    </div>
    <p v-if="error && !showEdit && !showQuestion && !showCampaign && !showOneshot && !showAssistant && !showAssistantInfo && !showTake && !showTakeInfo && !showAfterCampaign && !showAfterCampaignInfo && !showStatus" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading survey…" />

    <template v-if="survey && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" @click="openStatus">
                <span class="rb-muted">Status</span>
                <strong><span class="rb-pill" :class="survey.status === 'active' ? 'ok' : ''">{{ survey.status }}</span></strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'questions'">
                <span class="rb-muted">Questions</span>
                <strong>{{ survey.questions?.length || 0 }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'campaigns'">
                <span class="rb-muted">Campaigns</span>
                <strong>{{ campaigns.length }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openAssistant">
                <span class="rb-muted">Phone assistant</span>
                <strong class="rb-stat-name">{{ survey.call_assistant?.name || 'Not set' }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openTake">
                <span class="rb-muted">After each take</span>
                <strong class="rb-stat-name">{{ survey.take_assistant?.name || 'Not set' }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openAfterCampaign">
                <span class="rb-muted">After campaign</span>
                <strong class="rb-stat-name">{{ survey.completion_assistant?.name || 'Not set' }}</strong>
            </button>
        </div>

        <div class="rb-tabs">
            <button class="rb-tab" :class="{ on: tab === 'questions' }" type="button" @click="tab = 'questions'">Questions</button>
            <button class="rb-tab" :class="{ on: tab === 'campaigns' }" type="button" @click="tab = 'campaigns'">Campaigns</button>
        </div>

        <div v-if="tab === 'questions'" class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head">
                <h2>Questions</h2>
                <button class="rb-btn sm" type="button" @click="openNewQuestion">Add question</button>
            </div>
            <p class="rb-muted">These questions are used on the public web form and on survey phone calls.</p>
            <table class="rb-table">
                <thead><tr><th>#</th><th>Question</th><th>Type</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="(row, i) in survey.questions" :key="row.id">
                        <td>{{ i + 1 }}</td>
                        <td>
                            <strong>{{ row.question_text }}</strong>
                            <div class="rb-muted">{{ row.required ? 'required' : 'optional' }}</div>
                            <div v-if="followUpLabel(row)" class="rb-muted">{{ followUpLabel(row) }}</div>
                        </td>
                        <td><span class="rb-pill">{{ typeLabel(row.question_type) }}</span></td>
                        <td class="rb-row-actions">
                            <button class="rb-btn sm ghost" type="button" :disabled="i === 0" @click="moveQuestion(row, -1)">Up</button>
                            <button class="rb-btn sm ghost" type="button" :disabled="i === survey.questions.length - 1" @click="moveQuestion(row, 1)">Down</button>
                            <button class="rb-btn sm ghost" type="button" @click="openEditQuestion(row)">Edit</button>
                            <button class="rb-btn sm danger" type="button" @click="removeQuestion(row)">Delete</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!survey.questions?.length" class="rb-empty">No questions yet. Add some before sending a campaign.</p>
        </div>

        <div v-else class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head">
                <h2>Campaigns</h2>
                <div class="rb-row-actions">
                    <button class="rb-btn sm" type="button" :disabled="!canOneshot" @click="openOneshot">One-shot send</button>
                    <button class="rb-btn sm ghost" type="button" @click="showCampaign = true">Create campaign</button>
                </div>
            </div>
            <p class="rb-muted">A campaign is a group of contacts plus this survey. A one-shot is its own campaign for a single recipient.</p>
            <table class="rb-table">
                <thead><tr><th>Name</th><th>Status</th><th>Contacts</th><th>Responses</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="row in campaigns" :key="row.id">
                        <td>
                            <strong><RouterLink :to="`/surveys/${survey.id}/campaigns/${row.id}`">{{ row.name }}</RouterLink></strong>
                            <div class="rb-muted rb-clip">{{ row.description }}</div>
                        </td>
                        <td>
                            <span class="rb-pill" :class="row.status === 'active' ? 'ok' : ''">{{ row.status }}</span>
                            <span v-if="row.kind === 'oneshot'" class="rb-pill">one-shot</span>
                        </td>
                        <td>{{ row.survey_contacts_count ?? 0 }}</td>
                        <td>{{ row.responses_count ?? 0 }}</td>
                        <td class="rb-row-actions">
                            <RouterLink class="rb-btn sm" :to="`/surveys/${survey.id}/campaigns/${row.id}`">Dashboard</RouterLink>
                            <button class="rb-btn sm danger" type="button" @click="removeCampaign(row)">Delete</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!campaigns.length" class="rb-empty">No campaigns yet.</p>
        </div>
    </template>

    <FormModal v-if="showStatus" title="Survey status" @close="showStatus = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveStatus">
            <label>Status</label>
            <select v-model="statusValue" class="rb-select" autofocus>
                <option value="draft">draft</option>
                <option value="active">active</option>
                <option value="archived">archived</option>
            </select>
            <button class="rb-btn" type="submit" :disabled="savingStatus">{{ savingStatus ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showEdit" title="Edit survey" @close="showEdit = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveSurvey">
            <input v-model="editForm.title" class="rb-input" placeholder="Title" required autofocus>
            <textarea v-model="editForm.description" class="rb-textarea" placeholder="Description"></textarea>
            <select v-model="editForm.status" class="rb-select">
                <option value="draft">draft</option>
                <option value="active">active</option>
                <option value="archived">archived</option>
            </select>
            <button class="rb-btn" type="submit">Save</button>
        </form>
    </FormModal>

    <FormModal v-if="showAssistant" title="Phone call assistant" @close="closeAssistant">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <div class="rb-card-head" style="padding:0;margin:0 0 0.6rem">
            <p class="rb-muted" style="margin:0">Used when you call someone. Outbound calls skip the gatekeeper — this assistant greets them, lightly confirms they are the right person, then runs the survey.</p>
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

    <FormModal v-if="showTake" title="After each take" @close="closeTake">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <div class="rb-card-head" style="padding:0;margin:0 0 0.6rem">
            <p class="rb-muted" style="margin:0">When one person finishes this survey, run this assistant with their answers. This is not the campaign-done hook.</p>
            <button class="rb-btn sm ghost" type="button" @click="showTakeInfo = true">Info</button>
        </div>
        <form class="rb-form-compact" @submit.prevent="saveTake">
            <label>Assistant</label>
            <select v-model="takeForm.assistant_id" class="rb-select">
                <option value="">None — do not run anything</option>
                <option v-for="row in takeAssistants" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <label>Survey Prompt Text</label>
            <textarea v-model="takeForm.prompt" class="rb-textarea" rows="5" placeholder="Survey prompt text"></textarea>
            <label>Playbook <span class="rb-muted">(optional)</span></label>
            <select v-model="takeForm.playbook_id" class="rb-select">
                <option value="">None — one follow-up turn</option>
                <option v-for="row in playbooks" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <p class="rb-muted">When a playbook is picked, this assistant runs those steps with the answers. Leave it empty for the usual one-turn follow-up.</p>
            <button class="rb-btn" type="submit" :disabled="savingTake">{{ savingTake ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showTakeInfo" title="After each take" @close="showTakeInfo = false">
        <p>Each time a person finishes this survey — phone or web — RichBot starts a conversation with the assistant you pick. It sends your survey prompt text plus that one person's answers.</p>
        <p class="rb-muted">This runs per person, not when the whole campaign is done. Use After campaign for the campaign-wide default, or the campaign After campaign widget to override one campaign.</p>
        <p><strong>Examples</strong></p>
        <ul class="rb-help-list">
            <li>Email me this person's answers.</li>
            <li>If they said they want pizza, add a note on their contact.</li>
            <li>Thank them in a short recap and flag anything incomplete.</li>
        </ul>
        <button class="rb-btn" type="button" @click="showTakeInfo = false">Close</button>
    </FormModal>

    <FormModal v-if="showAssistantInfo" title="Phone call prompt" @close="showAssistantInfo = false">
        <p>The assistant you pick talks on outbound survey calls. Survey prompt text is optional extra instructions for that call — added on top of the usual soft identity check and survey tools.</p>
        <p class="rb-muted">Leave it blank to use the assistant as-is. This is not the after-each-take or after-campaign hook.</p>
        <p><strong>Examples</strong></p>
        <ul class="rb-help-list">
            <li>Keep the call under two minutes and skip small talk.</li>
            <li>If they mention a dietary restriction, ask one follow-up before moving on.</li>
            <li>Thank them by name and mention this is for Saturday dinner.</li>
        </ul>
        <button class="rb-btn" type="button" @click="showAssistantInfo = false">Close</button>
    </FormModal>

    <FormModal v-if="showAfterCampaign" title="After campaign" @close="closeAfterCampaign">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <div class="rb-card-head" style="padding:0;margin:0 0 0.6rem">
            <p class="rb-muted" style="margin:0">Default for when a whole campaign is done. New campaigns copy this assistant and prompt. A campaign can still override it in Settings.</p>
            <button class="rb-btn sm ghost" type="button" @click="showAfterCampaignInfo = true">Info</button>
        </div>
        <form class="rb-form-compact" @submit.prevent="saveAfterCampaign">
            <label>Assistant</label>
            <select v-model="afterCampaignForm.assistant_id" class="rb-select">
                <option value="">None — do not run anything</option>
                <option v-for="row in completionAssistants" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <label>Survey Prompt Text</label>
            <textarea v-model="afterCampaignForm.prompt" class="rb-textarea" rows="5" placeholder="Survey prompt text"></textarea>
            <label>Playbook <span class="rb-muted">(optional)</span></label>
            <select v-model="afterCampaignForm.playbook_id" class="rb-select">
                <option value="">None — one follow-up turn</option>
                <option v-for="row in playbooks" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <p class="rb-muted">When a playbook is picked, this assistant runs those steps with the campaign results.</p>
            <button class="rb-btn" type="submit" :disabled="savingAfterCampaign">{{ savingAfterCampaign ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showAfterCampaignInfo" title="After campaign" @close="showAfterCampaignInfo = false">
        <p>When every contact on a campaign has finished — or the campaign is marked completed — RichBot starts one conversation with the assistant. It sends your survey prompt text plus all of that campaign's results.</p>
        <p class="rb-muted">This is the survey default. New campaigns and one-shots copy it. Existing campaigns with nothing set also use it. The campaign After campaign widget can override one campaign without changing this default.</p>
        <p><strong>Examples</strong></p>
        <ul class="rb-help-list">
            <li>Summarize the answers and email me the consensus.</li>
            <li>Email me who wants pizza and who wants tacos.</li>
            <li>Write a short recap and list anyone who did not finish.</li>
        </ul>
        <button class="rb-btn" type="button" @click="showAfterCampaignInfo = false">Close</button>
    </FormModal>

    <FormModal v-if="showQuestion" :title="editingQuestion ? 'Edit question' : 'Add question'" @close="showQuestion = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveQuestion">
            <textarea v-model="questionForm.question_text" class="rb-textarea" placeholder="Question text" required autofocus></textarea>
            <select v-model="questionForm.question_type" class="rb-select">
                <option v-for="t in QUESTION_TYPES" :key="t.value" :value="t.value">{{ t.label }}</option>
            </select>
            <p v-if="questionForm.question_type === 'discussion'" class="rb-muted">
                Voice and the web take will keep discussing this topic, then ask if they are happy it was fully covered.
            </p>
            <p v-else-if="questionForm.question_type === 'repeatable'" class="rb-muted">
                Asks the same question for each item until they say that is all. Stored as one answer with every item listed.
            </p>
            <label class="rb-switch"><input v-model="questionForm.required" type="checkbox"> Required</label>
            <template v-if="showIfParents.length">
                <p class="rb-muted">Only ask this if an earlier question was answered a certain way. Leave blank to always ask it.</p>
                <label>Ask only if</label>
                <select v-model="questionForm.show_if_question_id" class="rb-select">
                    <option value="">Always ask this question</option>
                    <option v-for="row in showIfParents" :key="row.id" :value="String(row.id)">{{ row.question_text }}</option>
                </select>
                <template v-if="questionForm.show_if_question_id">
                    <label>Answer is</label>
                    <select v-if="showIfChoices.length" v-model="questionForm.show_if_answer" class="rb-select">
                        <option value="" disabled>Choose an answer</option>
                        <option v-for="choice in showIfChoices" :key="choice" :value="choice">{{ choice }}</option>
                    </select>
                    <input
                        v-else
                        v-model="questionForm.show_if_answer"
                        class="rb-input"
                        type="text"
                        placeholder="Yes"
                    >
                </template>
            </template>
            <template v-if="needsOptions">
                <p class="rb-muted">One option per line</p>
                <textarea v-model="questionForm.options_text" class="rb-textarea" placeholder="Yes&#10;No" required></textarea>
            </template>
            <template v-else-if="isInterview">
                <p class="rb-muted">Optional follow-up prompts, one per line. The interviewer should cover these.</p>
                <textarea v-model="questionForm.options_text" class="rb-textarea" placeholder="What happened first?&#10;How did that feel?"></textarea>
            </template>
            <template v-if="isRating">
                <label>Min</label>
                <input v-model.number="questionForm.rating_min" class="rb-input" type="number">
                <label>Max</label>
                <input v-model.number="questionForm.rating_max" class="rb-input" type="number">
            </template>
            <button class="rb-btn" type="submit">{{ editingQuestion ? 'Save question' : 'Add question' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showCampaign" title="Create campaign" @close="showCampaign = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="createCampaign">
            <input v-model="campaignForm.name" class="rb-input" placeholder="Campaign name" required autofocus>
            <textarea v-model="campaignForm.description" class="rb-textarea" placeholder="Description"></textarea>
            <label>Type</label>
            <select v-model="campaignForm.kind" class="rb-select">
                <option value="campaign">Campaign — many contacts, then send</option>
                <option value="oneshot">One-shot — single recipient</option>
            </select>
            <label>Status</label>
            <select v-model="campaignForm.status" class="rb-select">
                <option value="pending">Pending</option>
                <option value="active">Active</option>
                <option value="completed">Completed</option>
            </select>
            <label>Start</label>
            <input v-model="campaignForm.start_date" class="rb-input" type="date">
            <label>End</label>
            <input v-model="campaignForm.end_date" class="rb-input" type="date">
            <p class="rb-muted">After you create it, add contacts and send from the campaign page. After each take and After campaign defaults on this survey are copied onto the new campaign.</p>
            <button class="rb-btn" type="submit">Create campaign</button>
        </form>
    </FormModal>

    <FormModal v-if="showOneshot" title="One-shot send" @close="showOneshot = false">
        <p class="rb-muted">Sends this survey to one person as its own campaign and gives you a unique take link.</p>
        <p v-if="error" class="rb-error">{{ error }}</p>
        <template v-if="oneshotResult">
            <div class="rb-notice">
                Sent to {{ oneshotResult.contact?.name || oneshotResult.contact?.email || 'the contact' }}.
            </div>
            <label>Take link</label>
            <textarea class="rb-textarea" readonly :value="oneshotResult.url"></textarea>
            <div class="rb-row-actions">
                <button class="rb-btn" type="button" @click="copyOneshotLink">Copy link</button>
                <RouterLink class="rb-btn ghost" :to="`/surveys/${survey.id}/campaigns/${oneshotResult.campaign_id}`">Open campaign</RouterLink>
                <button class="rb-btn ghost" type="button" @click="oneshotResult = null">Send another</button>
            </div>
        </template>
        <form v-else @submit.prevent="sendOneshot">
            <p v-if="!canOneshot" class="rb-error">Add at least one question first.</p>
            <input v-model="contactQuery" class="rb-input" placeholder="Search contacts…">
            <div class="rb-check-list">
                <label v-for="row in directoryShown" :key="row.id" class="rb-switch">
                    <input
                        type="radio"
                        name="oneshot-contact"
                        :checked="String(oneshotForm.contact_id) === String(row.id)"
                        @change="pickContact(row)"
                    >
                    {{ contactName(row) }}
                    <span class="rb-muted">{{ row.email || formatPhone(row.phone) || '' }}</span>
                </label>
                <p v-if="!directoryShown.length" class="rb-empty">{{ contactQuery ? 'No contacts match.' : 'No saved contacts. Enter someone below.' }}</p>
            </div>
            <p class="rb-muted">Or add someone new</p>
            <input v-model="oneshotForm.name" class="rb-input" placeholder="Name">
            <input v-model="oneshotForm.email" class="rb-input" type="email" placeholder="Email">
            <input v-model="oneshotForm.phone" class="rb-input" placeholder="Phone">
            <label class="rb-switch">
                <input v-model="oneshotForm.send_email" type="checkbox" :disabled="!oneshotForm.email">
                Email the take link {{ oneshotForm.email ? '' : '(needs an email)' }}
            </label>
            <button class="rb-btn" type="submit" :disabled="sendingOneshot || !canOneshot">
                {{ sendingOneshot ? 'Sending…' : 'Send one-shot' }}
            </button>
        </form>
    </FormModal>
</template>
