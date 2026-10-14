<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { api } from '../api/client';
import { asList, contactName, formatPhone } from '../format';
import { useCallStore } from '../stores/call';
import { unlockAudio } from '../voiceClient';
import LoadingState from './LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const props = defineProps({
    title: { type: String, default: 'Call' },
});

const call = useCallStore();
const { loading, withLoad } = usePageLoad();
const error = ref('');
const assistants = ref([]);
const contacts = ref([]);
const paths = ref([]);
const surveys = ref([]);
const fromLines = ref([]);
const extraPhones = ref([]);
let extraKey = 0;

const form = reactive({
    caller: 'contact',
    target: 'ai',
    voice: 'assistant',
    caller_phone: '',
    target_phone: '',
    caller_contact_id: '',
    target_contact_id: '',
    assistant_id: '',
    conversation_path_id: '',
    survey_id: '',
    prompt: '',
    room: '',
    add_monitor: true,
    record_call: false,
    from_phone_number_id: '',
});

const callerContact = computed(() =>
    contacts.value.find((row) => String(row.id) === String(form.caller_contact_id))
);
const targetContact = computed(() =>
    contacts.value.find((row) => String(row.id) === String(form.target_contact_id))
);
const selectedSurvey = computed(() =>
    surveys.value.find((row) => String(row.id) === String(form.survey_id))
);
const contactsWithPhone = computed(() =>
    contacts.value.filter((row) => String(row.phone || '').trim())
);
const wantsAi = computed(() => form.target === 'ai' || form.voice !== 'none');
const isSurvey = computed(() => form.target === 'ai' && form.voice === 'survey');

function byName(a, b) {
    const left = String(contactName(a) || a.title || '');
    const right = String(contactName(b) || b.title || '');
    return left.localeCompare(right, undefined, { sensitivity: 'base' });
}

onMounted(async () => {
    try {
        await withLoad(async () => {
            const [a, c, path, s, lines] = await Promise.all([
                api.get('/me/assistants'),
                api.get('/contacts'),
                api.get('/conversation-paths'),
                api.get('/surveys'),
                api.get('/phone-numbers?pick=1&direction=outbound&provider=twilio').catch(() => []),
            ]);
            assistants.value = asList(a, ['assistants']).slice().sort(byName);
            contacts.value = asList(c, ['data', 'contacts']).slice().sort(byName);
            paths.value = asList(path).slice().sort(byName);
            surveys.value = asList(s).slice().sort(byName);
            fromLines.value = asList(lines);
            if (assistants.value[0]) {
                form.assistant_id = String(assistants.value[0].id);
            } else if (paths.value[0]) {
                form.voice = 'path';
                form.conversation_path_id = String(paths.value[0].id);
            } else if (surveys.value[0]) {
                form.voice = 'survey';
                form.survey_id = String(surveys.value[0].id);
            }
            if (surveys.value[0]) {
                form.survey_id = form.survey_id || String(surveys.value[0].id);
            }
            if (paths.value[0]) {
                form.conversation_path_id = form.conversation_path_id || String(paths.value[0].id);
            }
            if (contactsWithPhone.value[0]) {
                form.caller_contact_id = String(contactsWithPhone.value[0].id);
                form.target_contact_id = String(contactsWithPhone.value[1]?.id || contactsWithPhone.value[0].id);
            } else {
                form.caller = 'phone';
            }
        });
    } catch (e) {
        error.value = e.message;
    }
});

function setCaller(next) {
    form.caller = next;
}

function setTarget(next) {
    form.target = next;
    if (next === 'ai') {
        if (form.voice === 'none') {
            form.voice = 'assistant';
        }
    } else if (form.voice === 'survey') {
        form.voice = 'none';
    }
}

function setVoice(next) {
    form.voice = next;
}

function addExtraPhone() {
    extraPhones.value.push({ key: extraKey, value: '' });
    extraKey += 1;
}

function removeExtraPhone(key) {
    extraPhones.value = extraPhones.value.filter((row) => row.key !== key);
}

function callerPhone() {
    if (form.caller === 'contact') {
        return String(callerContact.value?.phone || '').trim();
    }
    if (form.caller === 'phone') {
        return form.caller_phone.trim();
    }
    return '';
}

function targetPhone() {
    if (form.target === 'contact') {
        return String(targetContact.value?.phone || '').trim();
    }
    if (form.target === 'phone') {
        return form.target_phone.trim();
    }
    return '';
}

function contactIdFromRow(row) {
    return row?.contact_id || row?.contact?.id || row?.contactGroup?.contact?.id || row?.contactGroup?.contact_id;
}

async function ensureContactId(phone) {
    if (form.caller === 'contact' && form.caller_contact_id && form.target === 'ai') {
        return Number(form.caller_contact_id);
    }
    if (form.target === 'contact' && form.target_contact_id) {
        return Number(form.target_contact_id);
    }
    const created = await api.post('/contacts', {
        name: selectedSurvey.value?.title || phone,
        phone,
    });
    return Number(created.id || created.data?.id);
}

async function findSurveyContact(campaignId, contactId) {
    const added = await api.post(`/survey-campaigns/${campaignId}/contacts`, {
        contact_ids: [contactId],
    });
    const fresh = (added.added_contacts || added.data || [])[0];
    if (fresh?.id) {
        return fresh;
    }
    const list = await api.get(`/survey-campaigns/${campaignId}/contacts`);
    const rows = asList(list, ['data', 'survey_contacts', 'contacts']);
    return rows.find((row) => String(contactIdFromRow(row)) === String(contactId)) || rows[0];
}

function joinOptions() {
    return {
        join: form.caller === 'web' || form.add_monitor,
        talk: form.caller === 'web',
        summary: callSummary(),
    };
}

function callSummary() {
    const caller = form.caller === 'web'
        ? 'This page'
        : (form.caller === 'contact'
            ? (callerContact.value?.name || 'Contact')
            : (form.caller_phone || 'Phone'));
    let target = 'AI';
    if (form.target === 'contact') {
        target = targetContact.value?.name || 'Contact';
    } else if (form.target === 'phone') {
        target = form.target_phone || 'Phone';
    } else if (form.voice === 'assistant') {
        target = assistants.value.find((row) => String(row.id) === String(form.assistant_id))?.name || 'Assistant';
    } else if (form.voice === 'path') {
        target = paths.value.find((row) => String(row.id) === String(form.conversation_path_id))?.name || 'Path';
    } else if (form.voice === 'survey') {
        target = selectedSurvey.value?.title || 'Survey';
    }
    return `${caller} → ${target}`;
}

async function startSurveyCall(phone) {
    if (!form.survey_id) {
        throw new Error('Pick a survey.');
    }
    const survey = selectedSurvey.value;
    const campaign = await api.post(`/surveys/${form.survey_id}/campaigns`, {
        name: survey?.title || 'Survey call',
        description: form.prompt.trim() || undefined,
        status: 'active',
    });
    const campaignId = campaign.id || campaign.data?.id;
    if (!campaignId) {
        throw new Error('Could not start a survey campaign.');
    }
    const contactId = await ensureContactId(phone);
    const surveyContact = await findSurveyContact(campaignId, contactId);
    if (!surveyContact?.id) {
        throw new Error('Could not add this number to the survey.');
    }
    const started = await api.post(
        `/survey-campaigns/${campaignId}/contacts/${surveyContact.id}/start-survey`,
        {
            style: 'casual',
            room: form.room || undefined,
            record_call: form.record_call,
        },
    );
    const info = started.data || started;
    await call.adopt(info, survey?.title || 'Survey', joinOptions());
}

function buildParties() {
    const extra = extraPhones.value.map((row) => row.value.trim()).filter(Boolean);
    const fromPhone = callerPhone();
    const toPhone = targetPhone();
    let phone_number = '';
    let contact_id;
    const additional = [...extra];

    if (form.target === 'ai') {
        phone_number = fromPhone;
        contact_id = form.caller === 'contact' ? form.caller_contact_id : undefined;
    } else if (form.caller === 'web') {
        phone_number = toPhone;
        contact_id = form.target === 'contact' ? form.target_contact_id : undefined;
    } else if (form.caller === 'contact' && form.target === 'contact') {
        phone_number = toPhone;
        contact_id = form.caller_contact_id;
    } else if (form.caller === 'contact' && form.target === 'phone') {
        phone_number = toPhone;
        contact_id = form.caller_contact_id;
    } else if (form.caller === 'phone' && form.target === 'contact') {
        phone_number = fromPhone;
        contact_id = form.target_contact_id;
    } else {
        phone_number = fromPhone;
        if (toPhone && toPhone !== fromPhone) {
            additional.unshift(toPhone);
        }
    }

    return {
        phone_number: phone_number || undefined,
        contact_id: contact_id || undefined,
        additional_phones: additional.length ? additional : undefined,
    };
}

function validate() {
    if (form.caller === 'contact' && !callerPhone()) {
        return 'Pick a caller contact with a phone number.';
    }
    if (form.caller === 'phone' && !callerPhone()) {
        return 'Enter the caller phone number.';
    }
    if (form.target === 'contact' && !targetPhone()) {
        return 'Pick a target contact with a phone number.';
    }
    if (form.target === 'phone' && !targetPhone()) {
        return 'Enter the target phone number.';
    }
    if (form.caller === 'contact' && form.target === 'contact'
        && form.caller_contact_id && form.caller_contact_id === form.target_contact_id) {
        return 'Caller and target need to be different contacts.';
    }
    if (form.caller === 'phone' && form.target === 'phone' && callerPhone() === targetPhone()) {
        return 'Caller and target need to be different numbers.';
    }
    if (form.target === 'ai' && form.voice === 'none') {
        return 'Pick an assistant, path, or survey.';
    }
    if (isSurvey.value && form.caller === 'web') {
        return 'A survey needs a contact or phone number to call.';
    }
    if (form.caller === 'web' && form.target === 'ai' && form.voice !== 'assistant') {
        return 'This page can talk to an assistant. Pick a phone or contact for a path or survey.';
    }
    if (wantsAi.value && form.voice === 'assistant') {
        if (!form.assistant_id) {
            return 'Pick an assistant.';
        }
        if (!form.prompt.trim()) {
            return 'Assistants need a prompt.';
        }
    }
    if (wantsAi.value && form.voice === 'path' && !form.conversation_path_id) {
        return 'Pick a conversation path.';
    }
    if (isSurvey.value && !form.survey_id) {
        return 'Pick a survey.';
    }
    return '';
}

async function submit() {
    error.value = '';
    const problem = validate();
    if (problem) {
        error.value = problem;
        return;
    }

    try {
        await unlockAudio();
        if (isSurvey.value) {
            await startSurveyCall(callerPhone());
            return;
        }
        const parties = buildParties();
        const payload = {
            ...parties,
            assistant_id: form.voice === 'assistant' ? form.assistant_id : undefined,
            conversation_path_id: form.voice === 'path' ? form.conversation_path_id : undefined,
            prompt: form.voice === 'assistant' ? form.prompt.trim() : undefined,
            room: form.room || undefined,
            add_monitor: form.add_monitor,
            record_call: form.record_call,
            from_phone_number_id: form.from_phone_number_id ? Number(form.from_phone_number_id) : undefined,
        };
        await call.start(payload, props.title, joinOptions());
    } catch (e) {
        error.value = e.data?.message || e.message;
        if (e.data?.errors) {
            error.value = Object.values(e.data.errors).flat().join(' ');
        }
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>{{ title }}</h1>
            <p class="rb-muted">
                Who is calling, and who they are calling. AI voice is optional.
                After you start, a call widget opens; Minimize sends it to the tray.
            </p>
        </div>
    </div>
    <p v-if="call.active" class="rb-ok">
        A call is in the tray.
        <button class="rb-btn sm" type="button" @click="call.restore()">Open</button>
    </p>
    <p v-if="error || call.error" class="rb-error">{{ error || call.error }}</p>
    <LoadingState v-if="loading" label="Loading call options…" />
    <div v-else class="rb-card rb-form-compact rb-call-form">
        <form @submit.prevent="submit">
            <label class="rb-section-label" style="margin-top:0">Caller</label>
            <div class="rb-seg" role="tablist" aria-label="Caller">
                <button type="button" :class="{ on: form.caller === 'contact' }" @click="setCaller('contact')">Contact</button>
                <button type="button" :class="{ on: form.caller === 'phone' }" @click="setCaller('phone')">Phone</button>
                <button type="button" :class="{ on: form.caller === 'web' }" @click="setCaller('web')">This page</button>
            </div>

            <template v-if="form.caller === 'contact'">
                <label>Contact</label>
                <select v-model="form.caller_contact_id" class="rb-select" required>
                    <option value="">Select a contact</option>
                    <option
                        v-for="row in contactsWithPhone"
                        :key="'c-'+row.id"
                        :value="String(row.id)"
                    >{{ contactName(row) }} ({{ formatPhone(row.phone) || row.phone }})</option>
                </select>
                <p v-if="!contactsWithPhone.length" class="rb-muted">No contacts have a phone number yet.</p>
            </template>
            <template v-else-if="form.caller === 'phone'">
                <label>Phone number</label>
                <input v-model="form.caller_phone" class="rb-input" type="tel" required placeholder="+1…">
            </template>
            <p v-else class="rb-muted" style="margin:0 0 0.7rem">Uses this page’s microphone.</p>

            <label class="rb-section-label">Target</label>
            <div class="rb-seg" role="tablist" aria-label="Target">
                <button type="button" :class="{ on: form.target === 'ai' }" @click="setTarget('ai')">AI</button>
                <button type="button" :class="{ on: form.target === 'contact' }" @click="setTarget('contact')">Contact</button>
                <button type="button" :class="{ on: form.target === 'phone' }" @click="setTarget('phone')">Phone</button>
            </div>

            <template v-if="form.target === 'contact'">
                <label>Contact</label>
                <div class="rb-field-row">
                    <select v-model="form.target_contact_id" class="rb-select" required>
                        <option value="">Select a contact</option>
                        <option
                            v-for="row in contactsWithPhone"
                            :key="'t-'+row.id"
                            :value="String(row.id)"
                        >{{ contactName(row) }} ({{ formatPhone(row.phone) || row.phone }})</option>
                    </select>
                    <button class="rb-btn ghost sm" type="button" aria-label="Add another number" @click="addExtraPhone">+</button>
                </div>
            </template>
            <template v-else-if="form.target === 'phone'">
                <label>Phone number</label>
                <div class="rb-field-row">
                    <input v-model="form.target_phone" class="rb-input" type="tel" required placeholder="+1…">
                    <button class="rb-btn ghost sm" type="button" aria-label="Add another number" @click="addExtraPhone">+</button>
                </div>
            </template>
            <template v-else>
                <div class="rb-field-row" style="margin-bottom:0.55rem">
                    <span class="rb-muted" style="flex:1">Assistant, path, or survey.</span>
                    <button v-if="!isSurvey" class="rb-btn ghost sm" type="button" aria-label="Add another number" @click="addExtraPhone">+</button>
                </div>
            </template>

            <template v-if="!isSurvey">
                <div v-for="row in extraPhones" :key="row.key" class="rb-field-row">
                    <input v-model="row.value" class="rb-input" type="tel" placeholder="Additional number">
                    <button class="rb-btn ghost sm" type="button" aria-label="Remove number" @click="removeExtraPhone(row.key)">×</button>
                </div>
            </template>

            <label class="rb-section-label">AI voice</label>
            <div class="rb-seg" role="tablist" aria-label="AI voice">
                <button
                    v-if="form.target !== 'ai'"
                    type="button"
                    :class="{ on: form.voice === 'none' }"
                    @click="setVoice('none')"
                >None</button>
                <button type="button" :class="{ on: form.voice === 'assistant' }" @click="setVoice('assistant')">Assistant</button>
                <button type="button" :class="{ on: form.voice === 'path' }" @click="setVoice('path')">Path</button>
                <button
                    v-if="form.target === 'ai'"
                    type="button"
                    :class="{ on: form.voice === 'survey' }"
                    @click="setVoice('survey')"
                >Survey</button>
            </div>

            <template v-if="form.target === 'ai' || form.voice !== 'none'">
                <template v-if="form.voice === 'assistant'">
                    <label>Assistant</label>
                    <select v-model="form.assistant_id" class="rb-select" required>
                        <option value="">Select an assistant</option>
                        <option v-for="row in assistants" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
                    </select>
                    <label>Prompt</label>
                    <textarea v-model="form.prompt" class="rb-textarea" rows="3" required placeholder="What should the assistant do on this call?"></textarea>
                </template>
                <template v-else-if="form.voice === 'path'">
                    <label>Conversation path</label>
                    <select v-model="form.conversation_path_id" class="rb-select" required>
                        <option value="">Select a path</option>
                        <option v-for="row in paths" :key="row.id" :value="String(row.id)">
                            {{ row.name }}{{ row.chat_capable ? '' : ' (voice-only)' }}
                        </option>
                    </select>
                </template>
                <template v-else-if="form.voice === 'survey'">
                    <label>Survey</label>
                    <select v-model="form.survey_id" class="rb-select" required>
                        <option value="">Select a survey</option>
                        <option v-for="row in surveys" :key="row.id" :value="String(row.id)">
                            {{ row.title }}{{ row.status && row.status !== 'active' ? ` (${row.status})` : '' }}
                        </option>
                    </select>
                    <p v-if="!surveys.length" class="rb-muted">No surveys yet.</p>
                    <label>Prompt <span class="rb-muted">(optional)</span></label>
                    <textarea v-model="form.prompt" class="rb-textarea" rows="2" placeholder="Optional note for this survey call"></textarea>
                </template>
            </template>

            <label>Call from</label>
            <select v-model="form.from_phone_number_id" class="rb-select">
                <option value="">System default</option>
                <option v-for="row in fromLines" :key="row.id" :value="String(row.id)">
                    {{ row.name }} · {{ row.e164 || row.number }}
                </option>
            </select>
            <p class="rb-muted">Leave this on system default unless this call should show a different Twilio number.</p>
            <label>Room name</label>
            <input v-model="form.room" class="rb-input" placeholder="Optional">
            <div class="rb-inline-checks">
                <label class="rb-check"><input v-model="form.add_monitor" type="checkbox"> Monitor</label>
                <label class="rb-check"><input v-model="form.record_call" type="checkbox"> Record call</label>
            </div>
            <p class="rb-muted" style="margin:-0.3rem 0 0.7rem">
                Monitor listens in this browser. Use Talk in the dock to jump in.
                Record saves audio on the server.
            </p>

            <button class="rb-btn" type="submit" :disabled="call.active">Start call</button>
        </form>
    </div>
</template>
