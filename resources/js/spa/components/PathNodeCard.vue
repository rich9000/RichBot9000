<script setup>
import { computed } from 'vue';
import PathToolBlock from './PathToolBlock.vue';
import {
    BRANCH_ACTIONS,
    CONDITION_TYPES,
    USER_DECISION_TYPES,
    VOICES,
    createNode,
    duplicateNode,
    applyNumberChoice,
    numberChoiceKey,
    numberChoices,
    nodeLabel,
    nodeProblems,
    nodeSummary,
} from '../pathNodes';

defineOptions({ name: 'PathNodeCard' });

const props = defineProps({
    node: { type: Object, required: true },
    index: { type: Number, required: true },
    catalogs: { type: Object, default: () => ({}) },
    stateKeys: { type: Array, default: () => [] },
    nested: { type: Boolean, default: false },
    canMoveUp: { type: Boolean, default: false },
    canMoveDown: { type: Boolean, default: false },
    insertHere: { type: Boolean, default: false },
});

const emit = defineEmits(['remove', 'move-up', 'move-down', 'duplicate', 'insert-after']);

const assistants = computed(() => props.catalogs.assistants || []);
const tools = computed(() => props.catalogs.tools || []);
const scripts = computed(() => props.catalogs.scripts || []);
const audioFiles = computed(() => props.catalogs.audioFiles || []);
const phoneLines = computed(() => props.catalogs.phoneNumbers || []);
const inboundLines = computed(() => phoneLines.value.filter((row) => row.direction === 'inbound' || row.direction === 'both'));
const outboundLines = computed(() => phoneLines.value.filter((row) => row.direction === 'outbound' || row.direction === 'both'));
const twilioNumbers = computed(() => props.catalogs.twilioNumbers || []);

function choicesFor(slot, lines) {
    return numberChoices(lines, twilioNumbers.value, slot);
}

function choiceKey(slot, lines) {
    return numberChoiceKey(slot, lines, twilioNumbers.value);
}

function chooseNumber(slot, event, lines) {
    applyNumberChoice(slot, event.target.value, lines, twilioNumbers.value);
}
const open = computed({
    get: () => Boolean(props.node._open),
    set: (value) => { props.node._open = value; },
});
const summary = computed(() => nodeSummary(props.node, props.catalogs));
const kind = computed(() => `${props.node.type}:${props.node.subtype}`);
const problems = computed(() => nodeProblems(props.node, props.catalogs));
const stepLabel = computed(() => (props.nested ? `Key ${props.index + 1}` : String(props.index + 1)));

function addBranch(type, subtype) {
    if (!Array.isArray(props.node.actions)) {
        props.node.actions = [];
    }
    const action = createNode(type, subtype);
    action._open = true;
    props.node.actions.push(action);
}

function removeBranch(index) {
    props.node.actions.splice(index, 1);
}

function moveBranch(index, delta) {
    const next = index + delta;
    if (next < 0 || next >= props.node.actions.length) {
        return;
    }
    const rows = props.node.actions;
    const [row] = rows.splice(index, 1);
    rows.splice(next, 0, row);
}

function numOrNull(value) {
    return value === '' || value == null ? null : Number(value);
}

function duplicateNested(action) {
    const copy = duplicateNode(action);
    copy._open = true;
    return copy;
}
</script>

<template>
    <article class="rb-path-node" :class="{ nested, 'is-insert': insertHere }">
        <header class="rb-path-node-head">
            <button class="rb-path-node-toggle" type="button" @click="open = !open">
                <span class="rb-path-step">{{ stepLabel }}</span>
                <span class="rb-pill">{{ nodeLabel(node) }}</span>
                <span v-if="problems.length" class="rb-pill warn">{{ problems[0] }}</span>
                <span v-if="problems.length > 1" class="rb-pill warn">+{{ problems.length - 1 }}</span>
                <span class="rb-muted rb-clip">{{ summary }}</span>
            </button>
            <div class="rb-row-actions">
                <button v-if="!nested" class="rb-btn sm ghost" type="button" :class="{ on: insertHere }" @click="$emit('insert-after')">After</button>
                <button class="rb-btn sm ghost" type="button" @click="$emit('duplicate')">Copy</button>
                <button class="rb-btn sm ghost" type="button" :disabled="!canMoveUp" @click="$emit('move-up')">Up</button>
                <button class="rb-btn sm ghost" type="button" :disabled="!canMoveDown" @click="$emit('move-down')">Down</button>
                <button class="rb-btn sm danger" type="button" @click="$emit('remove')">Delete</button>
            </div>
        </header>

        <div v-if="open" class="rb-path-node-body rb-form-compact">
            <template v-if="kind === 'entry:root' && node.options">
                <label class="rb-check"><input v-model="node.options.chat.enabled" type="checkbox"> Chat</label>
                <textarea v-if="node.options.chat.enabled" v-model="node.options.chat.welcomeMessage" class="rb-textarea" placeholder="Chat welcome"></textarea>
                <label class="rb-check"><input v-model="node.options.twilioInbound.enabled" type="checkbox"> Inbound line</label>
                <select v-if="node.options.twilioInbound.enabled" class="rb-select" :value="choiceKey(node.options.twilioInbound, inboundLines)" @change="chooseNumber(node.options.twilioInbound, $event, inboundLines)">
                    <option value="">Select a number</option>
                    <option v-for="row in choicesFor(node.options.twilioInbound, inboundLines)" :key="row.key" :value="row.key">{{ row.label }}</option>
                </select>
                <p v-if="node.options.twilioInbound.enabled && !choicesFor(node.options.twilioInbound, inboundLines).length" class="rb-muted">No inbound lines yet. Add one under Phone numbers.</p>
                <label class="rb-check"><input v-model="node.options.twilioOutbound.enabled" type="checkbox"> Outbound line</label>
                <select v-if="node.options.twilioOutbound.enabled" class="rb-select" :value="choiceKey(node.options.twilioOutbound, outboundLines)" @change="chooseNumber(node.options.twilioOutbound, $event, outboundLines)">
                    <option value="">Select a number</option>
                    <option v-for="row in choicesFor(node.options.twilioOutbound, outboundLines)" :key="row.key" :value="row.key">{{ row.label }}</option>
                </select>
                <textarea v-if="node.options.twilioOutbound.enabled" v-model="node.options.twilioOutbound.initialMessage" class="rb-textarea" placeholder="Initial message"></textarea>
            </template>

            <template v-else-if="kind === 'entry:chat'">
                <label>Welcome message
                    <textarea v-model="node.content.welcomeMessage" class="rb-textarea" placeholder="Spoken or shown at chat start"></textarea>
                </label>
            </template>

            <template v-else-if="kind === 'entry:twilioInbound'">
                <label>Inbound line
                    <select class="rb-select" :value="choiceKey(node.content, inboundLines)" @change="chooseNumber(node.content, $event, inboundLines)">
                        <option value="">Select a number</option>
                        <option v-for="row in choicesFor(node.content, inboundLines)" :key="row.key" :value="row.key">{{ row.label }}</option>
                    </select>
                </label>
            </template>

            <template v-else-if="kind === 'entry:twilioOutbound'">
                <label>Outbound line
                    <select class="rb-select" :value="choiceKey(node.content, outboundLines)" @change="chooseNumber(node.content, $event, outboundLines)">
                        <option value="">Select a number</option>
                        <option v-for="row in choicesFor(node.content, outboundLines)" :key="row.key" :value="row.key">{{ row.label }}</option>
                    </select>
                </label>
                <label>Initial message
                    <textarea v-model="node.content.initialMessage" class="rb-textarea"></textarea>
                </label>
            </template>

            <template v-else-if="kind === 'action:say'">
                <label>Text
                    <textarea v-model="node.content.say_text" class="rb-textarea" placeholder="What to say"></textarea>
                </label>
                <label>Voice
                    <select v-model="node.content.voice" class="rb-select">
                        <option v-for="voice in VOICES" :key="voice" :value="voice">{{ voice }}</option>
                    </select>
                </label>
            </template>

            <template v-else-if="kind === 'action:play'">
                <label>Audio file
                    <select v-model="node.content.audioFileId" class="rb-select">
                        <option :value="null">Select audio</option>
                        <option v-for="row in audioFiles" :key="row.id" :value="row.id">{{ row.name }}</option>
                    </select>
                </label>
                <label>Or URL
                    <input v-model="node.content.audioUrl" class="rb-input" placeholder="https://…">
                </label>
                <label>Loop count
                    <input v-model.number="node.content.loopCount" class="rb-input" type="number" min="0">
                </label>
            </template>

            <template v-else-if="kind === 'action:assistant'">
                <label>Assistant
                    <select :value="node.content.assistantId || ''" class="rb-select" @change="node.content.assistantId = numOrNull($event.target.value); node.content.assistant_id = node.content.assistantId">
                        <option value="">Select assistant</option>
                        <option v-for="row in assistants" :key="row.id" :value="row.id">{{ row.name }}</option>
                    </select>
                </label>
                <label>Node prompt
                    <textarea v-model="node.content.prompt" class="rb-textarea" placeholder="Extra instructions for this stop"></textarea>
                </label>
            </template>

            <template v-else-if="kind === 'action:script'">
                <label>Script
                    <select :value="node.content.scriptId || ''" class="rb-select" @change="node.content.scriptId = numOrNull($event.target.value)">
                        <option value="">Select script</option>
                        <option v-for="row in scripts" :key="row.id" :value="row.id">{{ row.name }}{{ row.path ? ` (${row.path})` : '' }}</option>
                    </select>
                </label>
            </template>

            <template v-else-if="kind === 'action:sms'">
                <label>Send to
                    <select v-model="node.content.smsType" class="rb-select">
                        <option value="user">User</option>
                        <option value="phone">Phone number</option>
                        <option value="customer">Customer field</option>
                    </select>
                </label>
                <input v-if="node.content.smsType === 'phone'" v-model="node.content.phoneNumber" class="rb-input" placeholder="Phone number">
                <input v-if="node.content.smsType === 'customer'" v-model="node.content.customerField" class="rb-input" placeholder="Customer field (e.g. phone_number)">
                <label>Message
                    <textarea v-model="node.content.message" class="rb-textarea"></textarea>
                </label>
            </template>

            <template v-else-if="kind === 'action:email'">
                <label>Send to
                    <select v-model="node.content.emailType" class="rb-select">
                        <option value="user">User</option>
                        <option value="address">Email address</option>
                        <option value="customer">Customer field</option>
                    </select>
                </label>
                <input v-if="node.content.emailType === 'address'" v-model="node.content.emailAddress" class="rb-input" placeholder="Email">
                <input v-if="node.content.emailType === 'customer'" v-model="node.content.customerField" class="rb-input" placeholder="Customer field (e.g. email)">
                <input v-model="node.content.subject" class="rb-input" placeholder="Subject">
                <label>Message
                    <textarea v-model="node.content.message" class="rb-textarea"></textarea>
                </label>
            </template>

            <template v-else-if="kind === 'action:wait'">
                <label>Wait type
                    <select v-model="node.content.waitType" class="rb-select">
                        <option value="fixed">Fixed time</option>
                        <option value="condition">Until script condition</option>
                    </select>
                </label>
                <label v-if="node.content.waitType === 'fixed'">Duration (seconds)
                    <input v-model.number="node.content.duration" class="rb-input" type="number" min="0">
                </label>
                <template v-else>
                    <label>Condition script
                        <select :value="node.content.scriptId || ''" class="rb-select" @change="node.content.scriptId = numOrNull($event.target.value)">
                            <option value="">Select script</option>
                            <option v-for="row in scripts" :key="row.id" :value="row.id">{{ row.name }}</option>
                        </select>
                    </label>
                    <label>Timeout (seconds)
                        <input v-model.number="node.content.timeout" class="rb-input" type="number" min="1">
                    </label>
                </template>
            </template>

            <template v-else-if="kind === 'action:transfer'">
                <label>Phone number
                    <input v-model="node.content.phoneNumber" class="rb-input" placeholder="+1…">
                </label>
            </template>

            <template v-else-if="kind === 'action:hangup'">
                <label>Reason
                    <input v-model="node.content.reason" class="rb-input" placeholder="Optional">
                </label>
            </template>

            <template v-else-if="kind === 'data:assistantTool'">
                <p class="rb-muted">Run tools and store results on path state. Parameter values can use <code>#key</code> to read earlier state.</p>
                <PathToolBlock :tools="node.content.tools" :catalog="tools" :state-keys="stateKeys" @update:tools="node.content.tools = $event" />
            </template>

            <template v-else-if="kind === 'decision:user'">
                <label>Decision type
                    <select v-model="node.content.userDecisionType" class="rb-select">
                        <option v-for="row in USER_DECISION_TYPES" :key="row.value" :value="row.value">{{ row.label }}</option>
                    </select>
                </label>
                <label>Prompt
                    <textarea v-model="node.content.message" class="rb-textarea" placeholder="Spoken before the choice"></textarea>
                </label>
                <label>Audio file
                    <select v-model="node.content.audioFileId" class="rb-select">
                        <option :value="null">None</option>
                        <option v-for="row in audioFiles" :key="row.id" :value="row.id">{{ row.name }}</option>
                    </select>
                </label>
            </template>

            <template v-else-if="kind === 'decision:conditional'">
                <label>Condition
                    <select v-model="node.content.conditionType" class="rb-select">
                        <option v-for="row in CONDITION_TYPES" :key="row.value" :value="row.value">{{ row.label }}</option>
                    </select>
                </label>
                <input v-if="node.content.conditionType !== 'script'" v-model="node.content.variable" class="rb-input" placeholder="path_state key">
                <input v-if="node.content.conditionType === 'propertyEquals'" v-model="node.content.value" class="rb-input" placeholder="Value">
                <label v-if="node.content.conditionType === 'script'">Script
                    <select :value="node.content.script || ''" class="rb-select" @change="node.content.script = numOrNull($event.target.value)">
                        <option value="">Select script</option>
                        <option v-for="row in scripts" :key="row.id" :value="row.id">{{ row.name }}</option>
                    </select>
                </label>
                <input v-model="node.content.description" class="rb-input" placeholder="Description">
            </template>

            <template v-else>
                <p class="rb-muted">Legacy node. Saved as-is. Use the classic builder if you need the full editor.</p>
                <textarea class="rb-textarea" :value="JSON.stringify(node.content || {}, null, 2)" readonly></textarea>
            </template>

            <div v-if="node.type === 'decision' && !nested" class="rb-path-branches">
                <p class="rb-section-label">Branches (DTMF 1 is the first key)</p>
                <PathNodeCard
                    v-for="(action, actionIndex) in (node.actions || [])"
                    :key="action.id || actionIndex"
                    :node="action"
                    :index="actionIndex"
                    :catalogs="catalogs"
                    :state-keys="stateKeys"
                    nested
                    :can-move-up="actionIndex > 0"
                    :can-move-down="actionIndex < (node.actions.length - 1)"
                    @remove="removeBranch(actionIndex)"
                    @move-up="moveBranch(actionIndex, -1)"
                    @move-down="moveBranch(actionIndex, 1)"
                    @duplicate="node.actions.splice(actionIndex + 1, 0, duplicateNested(action))"
                />
                <p v-if="!(node.actions || []).length" class="rb-empty">No branches yet.</p>
                <div class="rb-path-add">
                    <button
                        v-for="item in BRANCH_ACTIONS"
                        :key="item.subtype"
                        class="rb-btn sm ghost"
                        type="button"
                        @click="addBranch(item.type, item.subtype)"
                    >{{ item.label }}</button>
                </div>
            </div>
        </div>
    </article>
</template>
