function asList(questions) {
    return Array.isArray(questions) ? questions : [];
}

export function normalizeToken(type, value) {
    const raw = value === true ? 'yes' : value === false ? 'no' : String(value ?? '').trim().toLowerCase();
    if (!raw) {
        return '';
    }
    if (type === 'boolean') {
        if (['yes', 'y', 'true', '1', 'yeah', 'yep', 'sure'].includes(raw)) {
            return 'yes';
        }
        if (['no', 'n', 'false', '0', 'nope', 'nah'].includes(raw)) {
            return 'no';
        }
    }
    return raw;
}

function rawValues(value) {
    if (value == null || value === '') {
        return [];
    }
    if (Array.isArray(value)) {
        return value;
    }
    if (typeof value === 'object') {
        if (Array.isArray(value.turns)) {
            return value.turns;
        }
        if (Array.isArray(value.data)) {
            return value.data;
        }
        if (value.text != null && value.text !== '') {
            return [value.text];
        }
        if (value.data != null && value.data !== '') {
            return [value.data];
        }
        return [];
    }
    return [value];
}

export function hasAnswerValue(value) {
    if (value == null || value === '') {
        return false;
    }
    if (Array.isArray(value)) {
        return value.length > 0;
    }
    if (typeof value === 'object') {
        if (Array.isArray(value.turns)) {
            return value.turns.some((turn) => String(turn ?? '').trim() !== '');
        }
        if (Array.isArray(value.data)) {
            return value.data.length > 0;
        }
        return String(value.text ?? value.data ?? '').trim() !== '';
    }
    return String(value).trim() !== '';
}

export function isQuestionShown(question, questions, answersById, seen = new Set()) {
    const parentId = Number(question?.show_if_question_id || 0);
    if (!parentId) {
        return true;
    }
    const id = Number(question?.id || 0);
    if (id && seen.has(id)) {
        return false;
    }
    if (id) {
        seen.add(id);
    }
    if (id && parentId === id) {
        return false;
    }
    const parent = asList(questions).find((row) => Number(row.id) === parentId);
    if (!parent) {
        return false;
    }
    if (!isQuestionShown(parent, questions, answersById, seen)) {
        return false;
    }
    const answer = answersById?.[parentId];
    if (!hasAnswerValue(answer)) {
        return false;
    }
    const expected = String(question.show_if_answer || '')
        .split(',')
        .map((row) => normalizeToken(parent.question_type, row.trim()))
        .filter(Boolean);
    if (!expected.length) {
        return true;
    }
    const have = rawValues(answer)
        .map((row) => normalizeToken(parent.question_type, row))
        .filter(Boolean);
    return expected.some((want) => have.includes(want));
}

export function visibleQuestions(questions, answersById) {
    const list = asList(questions);
    return list.filter((question) => isQuestionShown(question, list, answersById));
}

export function showIfLabel(question, questions) {
    const parentId = Number(question?.show_if_question_id || 0);
    if (!parentId) {
        return '';
    }
    const parent = asList(questions).find((row) => Number(row.id) === parentId);
    let parentText = parent?.question_text || 'an earlier question';
    if (parentText.length > 48) {
        parentText = `${parentText.slice(0, 45)}…`;
    }
    const expected = String(question.show_if_answer || '').trim();
    if (!expected) {
        return `Only if they answer: ${parentText}`;
    }
    return `Only if “${parentText}” is ${expected}`;
}
