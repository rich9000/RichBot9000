<script setup>
import { computed, ref } from 'vue';
import { humanLabel } from '../format';

const props = defineProps({
    tools: { type: Array, default: () => [] },
    modelValue: { type: Array, default: () => [] },
    approvalIds: { type: Array, default: () => [] },
    showApproval: { type: Boolean, default: false },
    readonly: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'update:approvalIds']);
const q = ref('');

function asId(value) {
    return Number(value);
}

function groupName(row) {
    return row?.groups?.[0]?.name || row?.group?.name || 'Ungrouped';
}

const selectedIds = computed(() => (props.modelValue || []).map(asId));
const approvalSelected = computed(() => (props.approvalIds || []).map(asId));
const selectedCount = computed(() => selectedIds.value.length);

const groups = computed(() => {
    const needle = q.value.trim().toLowerCase();
    const selected = new Set(selectedIds.value);
    let rows = props.tools || [];
    if (props.readonly) {
        rows = rows.filter((row) => selected.has(asId(row.id)));
    }
    if (needle) {
        rows = rows.filter((row) =>
            String(row.name || '').toLowerCase().includes(needle)
            || String(row.description || '').toLowerCase().includes(needle)
            || String(groupName(row)).toLowerCase().includes(needle)
        );
    }
    const map = new Map();
    for (const row of rows) {
        const key = groupName(row);
        if (!map.has(key)) {
            map.set(key, []);
        }
        map.get(key).push(row);
    }
    return [...map.entries()]
        .sort((a, b) => (humanLabel(a[0]) || a[0]).localeCompare(humanLabel(b[0]) || b[0]))
        .map(([name, items]) => ({
            name: humanLabel(name) || name,
            items: items.slice().sort((a, b) => {
                const aOn = selected.has(asId(a.id)) ? 0 : 1;
                const bOn = selected.has(asId(b.id)) ? 0 : 1;
                return aOn - bOn || String(a.name).localeCompare(String(b.name));
            }),
        }));
});
</script>

<template>
    <div>
        <p class="rb-muted">{{ readonly ? (selectedCount + ' tools') : (selectedCount + ' selected') }}</p>
        <input v-if="tools.length > 8 || q" v-model="q" class="rb-input" placeholder="Search tools…">
        <div class="rb-check-list rb-check-list-tools">
            <template v-for="group in groups" :key="group.name">
                <div class="rb-check-group">{{ group.name }}</div>
                <label v-for="row in group.items" :key="row.id" class="rb-switch">
                    <input
                        v-if="!readonly"
                        type="checkbox"
                        :value="row.id"
                        :checked="selectedIds.includes(asId(row.id))"
                        @change="emit('update:modelValue', $event.target.checked
                            ? (selectedIds.includes(asId(row.id)) ? (modelValue || []) : [...(modelValue || []), row.id])
                            : (modelValue || []).filter((id) => asId(id) !== asId(row.id)))"
                    >
                    {{ row.name }}
                    <span v-if="showApproval && !readonly && selectedIds.includes(asId(row.id))" class="rb-muted" style="margin-left:0.5rem">
                        <label class="rb-check">
                            <input
                                type="checkbox"
                                :value="row.id"
                                :checked="approvalSelected.includes(asId(row.id))"
                                @change="emit('update:approvalIds', $event.target.checked
                                    ? (approvalSelected.includes(asId(row.id)) ? (approvalIds || []) : [...(approvalIds || []), row.id])
                                    : (approvalIds || []).filter((id) => asId(id) !== asId(row.id)))"
                            >
                            require approval
                        </label>
                    </span>
                </label>
            </template>
            <p v-if="!groups.length" class="rb-empty">{{ q ? 'No tools match.' : 'No tools.' }}</p>
        </div>
    </div>
</template>
