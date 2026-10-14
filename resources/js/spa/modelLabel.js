export function modelOptionLabel(row) {
    if (row?.provider && row?.api_model) {
        return `${row.name} (${row.provider} / ${row.api_model})`;
    }
    return `${row.name} (global budget)`;
}

export function usesGlobalBudget(row) {
    return !row?.provider || !row?.api_model;
}
