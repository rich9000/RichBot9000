<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import LoadingState from '../components/LoadingState.vue';
import { visibleQuestions as visibleFromAnswers } from '../surveySkip';

const route = useRoute();
const loading = ref(true);
const error = ref('');
const completed = ref(false);
const survey = ref(null);
const answers = ref({});
const index = ref(0);
const startedAt = ref(new Date().toISOString());
const interviewDraft = ref('');
const otherNotes = ref({});

const questions = computed(() => survey.value?.questions || []);
const visibleQuestions = computed(() => visibleFromAnswers(questions.value, answers.value));
const current = computed(() => visibleQuestions.value[index.value] || null);
const isLast = computed(() => index.value >= visibleQuestions.value.length - 1);
const progress = computed(() => {
    if (!visibleQuestions.value.length) {
        return 0;
    }
    return Math.round(((index.value + 1) / visibleQuestions.value.length) * 100);
});

function isInterview(question) {
    return question && (question.question_type === 'discussion' || question.question_type === 'repeatable');
}

function probes(question) {
    const options = question?.options;
    if (Array.isArray(options?.probes)) {
        return options.probes.filter(Boolean);
    }
    if (Array.isArray(options) && options.every((row) => typeof row === 'string')) {
        return options.filter(Boolean);
    }
    return [];
}

function interviewState(id) {
    const value = answers.value[id];
    if (value && typeof value === 'object' && !Array.isArray(value)) {
        return value;
    }
    return { turns: [], done: false };
}

onMounted(async () => {
    try {
        const response = await fetch(`/api/survey-take/${route.params.token}`, { headers: { Accept: 'application/json' } });
        const data = await response.json();
        if (!response.ok) {
            throw new Error(data.message || 'This survey link is not available.');
        }
        survey.value = data.survey;
        completed.value = !!data.completed;
        if (data.started_at) {
            startedAt.value = data.started_at;
        }
        const seed = {};
        (data.survey?.questions || []).forEach((q) => {
            if (Object.prototype.hasOwnProperty.call(data.answers || {}, q.id) || Object.prototype.hasOwnProperty.call(data.answers || {}, String(q.id))) {
                seed[q.id] = (data.answers || {})[q.id] ?? (data.answers || {})[String(q.id)];
            } else if (isInterview(q)) {
                seed[q.id] = { turns: [], done: false };
            } else {
                seed[q.id] = q.question_type === 'multiple_choice' ? [] : '';
            }
        });
        answers.value = seed;
        if (!completed.value) {
            const list = visibleFromAnswers(questions.value, answers.value);
            const first = list.findIndex((q) => {
                if (isInterview(q)) {
                    const state = seed[q.id] || {};
                    return !state.done;
                }
                const value = seed[q.id];
                if (Array.isArray(value)) {
                    return value.length === 0;
                }
                return String(value ?? '').trim() === '';
            });
            index.value = first >= 0 ? first : 0;
        }
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
});

watch(index, () => {
    interviewDraft.value = '';
});

watch(visibleQuestions, (list) => {
    if (index.value >= list.length) {
        index.value = Math.max(0, list.length - 1);
    }
});

function isOtherOption(option) {
    return /^other$/i.test(String(option || '').trim());
}

function otherChosen(question) {
    if (!question) {
        return false;
    }
    const value = answers.value[question.id];
    if (Array.isArray(value)) {
        return value.some((option) => isOtherOption(option));
    }
    return isOtherOption(value);
}

function withOther(question, value) {
    const note = String(otherNotes.value[question.id] || '').trim();
    if (Array.isArray(value)) {
        return value.map((option) => (isOtherOption(option) && note ? `Other: ${note}` : option));
    }
    if (isOtherOption(value) && note) {
        return `Other: ${note}`;
    }
    return value;
}

function toggleChoice(id, option) {
    const currentValue = Array.isArray(answers.value[id]) ? [...answers.value[id]] : [];
    const at = currentValue.indexOf(option);
    if (at >= 0) {
        currentValue.splice(at, 1);
    } else {
        currentValue.push(option);
    }
    answers.value[id] = currentValue;
}

function ratingValues(question) {
    const min = Number(question?.options?.min ?? 1);
    const max = Number(question?.options?.max ?? 5);
    const out = [];
    for (let n = min; n <= max; n += 1) {
        out.push(n);
    }
    return out;
}

function addInterviewTurn() {
    const q = current.value;
    const text = interviewDraft.value.trim();
    if (!q || !text) {
        error.value = q?.question_type === 'repeatable' ? 'Add an item first.' : 'Add a thought first.';
        return;
    }
    error.value = '';
    const state = interviewState(q.id);
    answers.value[q.id] = { turns: [...(state.turns || []), text], done: false };
    interviewDraft.value = '';
}

function finishInterview() {
    const q = current.value;
    if (!q) {
        return;
    }
    if (interviewDraft.value.trim()) {
        addInterviewTurn();
    }
    const state = interviewState(q.id);
    if (!(state.turns || []).length && q.required) {
        error.value = q.question_type === 'repeatable'
            ? 'Add at least one item, or go back if this is optional.'
            : 'Add at least one thought, then say you are done.';
        return;
    }
    error.value = '';
    answers.value[q.id] = { ...interviewState(q.id), done: true };
}

function currentValid() {
    const q = current.value;
    if (!q || !q.required) {
        if (isInterview(q) && q) {
            return Boolean(interviewState(q.id).done);
        }
        return true;
    }
    if (isInterview(q)) {
        const state = interviewState(q.id);
        return Boolean(state.done && (state.turns || []).length);
    }
    const value = answers.value[q.id];
    if (otherChosen(q) && !String(otherNotes.value[q.id] || '').trim()) {
        return false;
    }
    if (Array.isArray(value)) {
        return value.length > 0;
    }
    return String(value ?? '').trim() !== '';
}

function next() {
    if (isInterview(current.value) && !interviewState(current.value.id).done) {
        error.value = current.value.question_type === 'repeatable'
            ? 'Add items, then tap That’s all.'
            : 'When you are happy this was fully discussed, tap That’s all.';
        return;
    }
    if (!currentValid()) {
        error.value = 'Please answer this question.';
        return;
    }
    error.value = '';
    if (!isLast.value) {
        index.value += 1;
    }
}

async function submit() {
    if (isInterview(current.value) && !interviewState(current.value.id).done) {
        error.value = current.value.question_type === 'repeatable'
            ? 'Add items, then tap That’s all.'
            : 'When you are happy this was fully discussed, tap That’s all.';
        return;
    }
    if (!currentValid()) {
        error.value = 'Please answer this question.';
        return;
    }
    error.value = '';
    const payload = {
        started_at: startedAt.value,
        answers: visibleQuestions.value.map((q) => {
            if (isInterview(q)) {
                const turns = interviewState(q.id).turns || [];
                return {
                    question_id: q.id,
                    answer_text: turns.join('\n\n'),
                    answer_data: { mode: q.question_type, turns },
                };
            }
            const value = withOther(q, answers.value[q.id]);
            if (Array.isArray(value)) {
                return { question_id: q.id, answer_text: value.join(', '), answer_data: value };
            }
            return { question_id: q.id, answer_text: String(value ?? ''), answer_data: value };
        }),
    };
    try {
        const response = await fetch(`/api/survey-take/${route.params.token}`, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok && response.status !== 409) {
            throw new Error(data.message || 'Could not submit the survey.');
        }
        completed.value = true;
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-take">
        <div class="rb-card" style="max-width:640px;margin:2rem auto">
            <LoadingState v-if="loading" label="Loading survey…" />
            <p v-else-if="error && !survey" class="rb-error">{{ error }}</p>
            <template v-else-if="completed">
                <h1>Thank you</h1>
                <p class="rb-muted">Your response for {{ survey?.title }} was submitted.</p>
            </template>
            <template v-else-if="survey">
                <h1>{{ survey.title }}</h1>
                <p class="rb-muted">{{ survey.description }}</p>
                <div class="rb-take-progress"><span :style="{ width: progress + '%' }"></span></div>
                <p v-if="error" class="rb-error">{{ error }}</p>
                <p v-if="!questions.length" class="rb-empty">This survey has no questions.</p>
                <p v-else-if="!visibleQuestions.length" class="rb-empty">No questions apply yet.</p>
                <template v-else-if="current">
                    <p class="rb-muted">Question {{ index + 1 }} of {{ visibleQuestions.length }}</p>
                    <h2>{{ current.question_text }} <span v-if="current.required" class="rb-error">*</span></h2>
                    <p v-if="current.question_type === 'discussion'" class="rb-muted">
                        Talk this through. We will ask if you are happy it was fully discussed before moving on.
                    </p>
                    <p v-else-if="current.question_type === 'repeatable'" class="rb-muted">
                        Add each item. Keep going until you have no more, then tap That’s all.
                    </p>
                    <ul v-if="probes(current).length" class="rb-take-probes">
                        <li v-for="probe in probes(current)" :key="probe">{{ probe }}</li>
                    </ul>

                    <template v-if="isInterview(current)">
                        <div v-if="(interviewState(current.id).turns || []).length" class="rb-take-log">
                            <p v-for="(turn, i) in interviewState(current.id).turns" :key="i" class="rb-take-turn">{{ turn }}</p>
                        </div>
                        <textarea
                            v-if="!interviewState(current.id).done"
                            v-model="interviewDraft"
                            class="rb-textarea"
                            :placeholder="current.question_type === 'repeatable' ? 'Next item…' : 'Add more about this…'"
                            rows="3"
                        ></textarea>
                        <p v-else class="rb-ok">Marked as done for this question.</p>
                        <div v-if="!interviewState(current.id).done" class="rb-row-actions" style="margin-top:0.6rem">
                            <button class="rb-btn ghost" type="button" @click="addInterviewTurn">
                                {{ current.question_type === 'repeatable' ? 'Add item' : 'Add more' }}
                            </button>
                            <button class="rb-btn" type="button" @click="finishInterview">That’s all</button>
                        </div>
                    </template>
                    <input
                        v-else-if="current.question_type === 'text'"
                        v-model="answers[current.id]"
                        class="rb-input"
                        type="text"
                    >
                    <textarea
                        v-else-if="current.question_type === 'paragraph'"
                        v-model="answers[current.id]"
                        class="rb-textarea"
                    ></textarea>
                    <input
                        v-else-if="current.question_type === 'date'"
                        v-model="answers[current.id]"
                        class="rb-input"
                        type="date"
                    >
                    <div v-else-if="current.question_type === 'single_choice'" class="rb-take-choices">
                        <label v-for="option in (current.options || [])" :key="option" class="rb-switch">
                            <input v-model="answers[current.id]" type="radio" :value="option"> {{ option }}
                        </label>
                    </div>
                    <div v-else-if="current.question_type === 'multiple_choice'" class="rb-take-choices">
                        <label v-for="option in (current.options || [])" :key="option" class="rb-switch">
                            <input type="checkbox" :checked="(answers[current.id] || []).includes(option)" @change="toggleChoice(current.id, option)">
                            {{ option }}
                        </label>
                    </div>
                    <label v-if="otherChosen(current)" class="rb-field" style="margin-top:.75rem">
                        What did you mean by Other?
                        <input v-model="otherNotes[current.id]" class="rb-input" type="text" placeholder="chicken noodle soup">
                    </label>
                    <div v-else-if="current.question_type === 'rating'" class="rb-take-choices rb-take-rating">
                        <label v-for="n in ratingValues(current)" :key="n" class="rb-switch">
                            <input v-model="answers[current.id]" type="radio" :value="String(n)"> {{ n }}
                        </label>
                    </div>
                    <div v-else-if="current.question_type === 'boolean'" class="rb-take-choices">
                        <label class="rb-switch"><input v-model="answers[current.id]" type="radio" value="Yes"> Yes</label>
                        <label class="rb-switch"><input v-model="answers[current.id]" type="radio" value="No"> No</label>
                    </div>
                    <input
                        v-else
                        v-model="answers[current.id]"
                        class="rb-input"
                        type="text"
                    >
                    <div class="rb-row-actions" style="margin-top:1rem">
                        <button class="rb-btn ghost" type="button" :disabled="index === 0" @click="index -= 1">Previous</button>
                        <button
                            v-if="!isLast"
                            class="rb-btn"
                            type="button"
                            :disabled="isInterview(current) && !interviewState(current.id).done"
                            @click="next"
                        >Next</button>
                        <button
                            v-else
                            class="rb-btn"
                            type="button"
                            :disabled="isInterview(current) && !interviewState(current.id).done"
                            @click="submit"
                        >Submit</button>
                    </div>
                </template>
            </template>
        </div>
    </div>
</template>
