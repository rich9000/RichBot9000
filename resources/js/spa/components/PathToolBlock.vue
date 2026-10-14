<script setup>
import { computed, ref } from 'vue';
import { createToolSlot, makeId, pathStateKeyFromName, toolReady } from '../pathNodes';

const props = defineProps({
    tools: { type: Array, default: () => [] },
    catalog: { type: Array, default: () => [] },
    stateKeys: { type: Array, default: () => [] },
});

const emit = defineEmits(['update:tools']);
const q = ref('');
const listId = `path-keys-${makeId()}`;

const slots = computed(() => props.tools || []);
const shown = computed(() => {
    const needle = q.value.trim().toLowerCase();
    const rows = [...props.catalog].sort((a, b) => Number(toolReady(b)) - Number(toolReady(a)) || String(a.name).localeCompare(String(b.name)));
    const filtered = needle
        ? rows.filter((row) => `${row.name} ${row.description || ''}`.toLowerCase().includes(needle))
        : rows;
    const selected = slots.value
        .map((slot) => findTool(slot.toolId))
        .filter((tool) => tool && !filtered.some((row) => String(row.id) === String(tool.id)));
    return [...selected, ...filtered];
});

function findTool(id) {
    return props.catalog.find((row) => String(row.id) === String(id));
}

function setSlots(next) {
    emit('update:tools', next);
}

function add() {
    setSlots([...slots.value, createToolSlot()]);
}

function remove(index) {
    setSlots(slots.value.filter((_, i) => i !== index));
}

function patch(index, fields) {
    setSlots(slots.value.map((slot, i) => (i === index ? { ...slot, ...fields } : slot)));
}

function pickTool(index, toolId) {
    const tool = findTool(toolId);
    const current = slots.value[index] || createToolSlot();
    const parameters = {};
    (tool?.parameters || []).forEach((param) => {
        parameters[param.name] = current.parameters?.[param.name] || '';
    });
    patch(index, {
        toolId: toolId ? Number(toolId) : null,
        parameters,
        pathStateKey: current.pathStateKey || pathStateKeyFromName(tool?.name),
    });
}

function setParam(index, name, value) {
    const current = slots.value[index] || createToolSlot();
    patch(index, { parameters: { ...(current.parameters || {}), [name]: value } });
}

function insertHash(index, name) {
    const current = slots.value[index]?.parameters?.[name] || '';
    if (current.startsWith('#')) {
        return;
    }
    setParam(index, name, `#${current}`);
}
</script>

<template>
    <div>
        <input v-if="catalog.length > 8" v-model="q" class="rb-input" placeholder="Filter tools…">
        <datalist :id="listId">
            <option v-for="key in stateKeys" :key="key" :value="`#${key}`"></option>
        </datalist>
        <div v-for="(slot, index) in slots" :key="index" class="rb-path-tool">
            <div class="rb-field-row">
                <select
                    class="rb-select"
                    :value="slot.toolId || ''"
                    @change="pickTool(index, $event.target.value)"
                >
                    <option value="">Select a tool</option>
                    <option v-for="row in shown" :key="row.id" :value="row.id">
                        {{ row.name }}{{ toolReady(row) ? '' : ' (no executor)' }}
                    </option>
                </select>
                <button class="rb-btn sm danger" type="button" @click="remove(index)">Remove</button>
            </div>
            <p v-if="slot.toolId && findTool(slot.toolId)" class="rb-muted">{{ findTool(slot.toolId).description }}</p>
            <p v-if="slot.toolId && findTool(slot.toolId) && !toolReady(findTool(slot.toolId))" class="rb-warn">
                This tool has no executor_class / executor_method. Run <code>php artisan tools:check</code>.
            </p>
            <p v-else-if="slot.toolId && !findTool(slot.toolId)" class="rb-warn">Tool {{ slot.toolId }} is not in the catalog.</p>
            <template v-if="findTool(slot.toolId)?.parameters?.length">
                <label
                    v-for="param in findTool(slot.toolId).parameters"
                    :key="param.name"
                    class="rb-form-compact"
                >
                    {{ param.name }}{{ param.required ? ' *' : '' }}
                    <div class="rb-field-row">
                        <input
                            class="rb-input"
                            :list="listId"
                            :value="slot.parameters?.[param.name] || ''"
                            :placeholder="param.description || (param.type || 'value')"
                            @input="setParam(index, param.name, $event.target.value)"
                        >
                        <button class="rb-btn sm ghost" type="button" title="Prefix with # to read path state" @click="insertHash(index, param.name)">#</button>
                    </div>
                </label>
            </template>
            <label class="rb-form-compact">
                Path state key
                <input
                    class="rb-input"
                    :value="slot.pathStateKey || ''"
                    placeholder="Where to store the result (e.g. weather)"
                    @input="patch(index, { pathStateKey: $event.target.value })"
                >
            </label>
        </div>
        <p v-if="!slots.length" class="rb-empty">No tools on this node yet.</p>
        <button class="rb-btn sm ghost" type="button" @click="add">Add tool</button>
    </div>
</template>
