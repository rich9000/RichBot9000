<script setup>
import { computed, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { filterRows } from '../format';
import { orchLabels, orchTone, pageInventory, statusLabels, statusTone } from '../pageInventory';

const q = ref('');
const group = ref('all');

const groups = ['all', 'Orchestrator', 'Admin', 'User', 'Admin leftover', 'Skip'];

const shown = computed(() => {
    let rows = pageInventory;
    if (group.value === 'Orchestrator') {
        rows = rows.filter((row) => row.orch === 'dept' || row.orch === 'child');
    } else if (group.value !== 'all') {
        rows = rows.filter((row) => row.group === group.value);
    }
    return filterRows(rows, q.value, ['path', 'name', 'need', 'status', 'caution', 'dept']);
});

const counts = computed(() => {
    const all = pageInventory;
    return {
        total: all.length,
        live: all.filter((row) => row.status === 'live').length,
        thin: all.filter((row) => row.status === 'thin').length,
        orchDept: all.filter((row) => row.orch === 'dept').length,
        orchChild: all.filter((row) => row.orch === 'child').length,
        gap: all.filter((row) => row.status === 'live' && !row.orch).length,
    };
});

function canOpen(row) {
    if (!row.path || !row.path.startsWith('/') || row.status === 'skip') {
        return false;
    }
    return !row.path.includes(':');
}

function linkTo(row) {
    const qIndex = row.path.indexOf('?');
    if (qIndex === -1) {
        return row.path;
    }
    const query = {};
    new URLSearchParams(row.path.slice(qIndex + 1)).forEach((value, key) => {
        query[key] = value;
    });
    return { path: row.path.slice(0, qIndex), query };
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>App pages</h1>
            <p class="rb-muted">
                What exists on /app, what it should do, and status.
                Site Manager departments are <code>orchestrator_show_page</code> / route-to default paths.
                Child pages are list/{id} or create screens it is allowed to open from that department.
                Opening this page does not write to the database.
            </p>
        </div>
        <RouterLink class="rb-btn ghost" to="/admin/dashboard">Admin dashboard</RouterLink>
    </div>

    <div class="rb-stats">
        <div class="rb-stat">
            <span class="rb-muted">Pages listed</span>
            <strong>{{ counts.total }}</strong>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Live</span>
            <strong>{{ counts.live }}</strong>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Site Manager depts</span>
            <strong>{{ counts.orchDept }}</strong>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Orch. child pages</span>
            <strong>{{ counts.orchChild }}</strong>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Live, not in roster</span>
            <strong>{{ counts.gap }}</strong>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Thin vs /webapp</span>
            <strong>{{ counts.thin }}</strong>
        </div>
    </div>

    <div class="rb-row-actions" style="margin-bottom:1rem">
        <button
            v-for="item in groups"
            :key="item"
            class="rb-pill"
            :class="{ on: group === item }"
            type="button"
            @click="group = item"
        >{{ item === 'all' ? 'All' : item }}</button>
    </div>
    <input v-model="q" class="rb-search" placeholder="Filter path, name, department, functionality…">

    <section class="rb-card">
        <table class="rb-table">
            <thead>
                <tr>
                    <th>Group</th>
                    <th>Page</th>
                    <th>Path</th>
                    <th>Functionality</th>
                    <th>Site Manager</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in shown" :key="row.group + row.path">
                    <td class="rb-nowrap">{{ row.group }}</td>
                    <td>
                        <strong>{{ row.name }}</strong>
                        <div v-if="row.caution" class="rb-muted">{{ row.caution }}</div>
                    </td>
                    <td class="rb-nowrap">
                        <RouterLink v-if="canOpen(row)" :to="linkTo(row)">{{ row.path }}</RouterLink>
                        <span v-else class="rb-muted">{{ row.path }}</span>
                    </td>
                    <td>{{ row.need }}</td>
                    <td>
                        <span v-if="row.orch" class="rb-pill" :class="orchTone[row.orch]">
                            {{ orchLabels[row.orch] }}{{ row.dept ? ' · ' + row.dept : '' }}
                        </span>
                        <span v-else class="rb-muted">—</span>
                    </td>
                    <td>
                        <span class="rb-pill" :class="statusTone[row.status]">{{ statusLabels[row.status] }}</span>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">No pages match.</p>
    </section>
</template>
