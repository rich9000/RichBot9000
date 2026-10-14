const STOP = /[^a-z0-9']+/g;
const FILLER = new Set(['um', 'uh', 'uhh', 'uhm', 'er', 'erm', 'ah', 'hmm']);
const CONTRACTIONS = {
    "i'm": ['i', 'am'],
    "you're": ['you', 'are'],
    "we're": ['we', 'are'],
    "they're": ['they', 'are'],
    "it's": ['it', 'is'],
    "that's": ['that', 'is'],
    "there's": ['there', 'is'],
    "here's": ['here', 'is'],
    "what's": ['what', 'is'],
    "who's": ['who', 'is'],
    "let's": ['let', 'us'],
    "don't": ['do', 'not'],
    "doesn't": ['does', 'not'],
    "didn't": ['did', 'not'],
    "won't": ['will', 'not'],
    "can't": ['can', 'not'],
    "isn't": ['is', 'not'],
    "aren't": ['are', 'not'],
    "wasn't": ['was', 'not'],
    "weren't": ['were', 'not'],
    "haven't": ['have', 'not'],
    "hasn't": ['has', 'not'],
    "wouldn't": ['would', 'not'],
    "shouldn't": ['should', 'not'],
    "couldn't": ['could', 'not'],
};

export function normalizeWords(text) {
    const raw = String(text || '')
        .toLowerCase()
        .replace(/```[\s\S]*?```/g, ' ')
        .replace(/`[^`]+`/g, ' ')
        .replace(/!\[[^\]]*]\([^)]+\)/g, ' ')
        .replace(/\[([^\]]+)]\([^)]+\)/g, '$1')
        .replace(/https?:\/\/\S+/g, ' ')
        .replace(/^#{1,6}\s+/gm, '')
        .replace(/[*_~>]+/g, ' ')
        .replace(STOP, ' ')
        .split(/\s+/)
        .map((word) => word.replace(/^'+|'+$/g, ''))
        .filter(Boolean);
    const words = [];
    raw.forEach((word) => {
        const expanded = CONTRACTIONS[word];
        if (expanded) {
            words.push(...expanded);
            return;
        }
        words.push(word);
    });
    return words;
}

export function parseScript(raw) {
    const text = String(raw || '').replace(/\r\n/g, '\n');
    if (!text.trim()) {
        return [];
    }
    const lines = text.split('\n');
    const chunks = [];
    let buf = [];

    function flush() {
        const part = buf.join('\n').trim();
        buf = [];
        if (part) {
            chunks.push(part);
        }
    }

    for (const line of lines) {
        if (/^#{1,6}\s/.test(line) && buf.length) {
            flush();
            buf.push(line);
            continue;
        }
        if (!line.trim()) {
            flush();
            continue;
        }
        buf.push(line);
    }
    flush();

    let wordStart = 0;
    return chunks.map((part, id) => {
        const words = normalizeWords(part);
        const paragraph = { id, raw: part, words, wordStart };
        wordStart += words.length;
        return paragraph;
    });
}

const SWAP = {
    and: 'then',
    then: 'and',
};

function sameIsh(a, b) {
    if (a === b) {
        return true;
    }
    if (!a || !b) {
        return false;
    }
    if (SWAP[a] === b || SWAP[b] === a) {
        return true;
    }
    if (a.length >= 3 && b.length >= 3 && (a.startsWith(b) || b.startsWith(a))) {
        return true;
    }
    if (a.length >= 4 && b.length >= 4 && (a.startsWith(b.slice(0, 4)) || b.startsWith(a.slice(0, 4)))) {
        return true;
    }
    return false;
}

function scoreRun(needle, hay, hayStart) {
    let ni = 0;
    let hi = hayStart;
    let matched = 0;
    let misses = 0;
    while (ni < needle.length && FILLER.has(needle[ni])) {
        ni += 1;
    }
    while (ni < needle.length && hi < hay.length) {
        if (FILLER.has(needle[ni])) {
            ni += 1;
            continue;
        }
        if (sameIsh(needle[ni], hay[hi])) {
            matched += 1;
            ni += 1;
            hi += 1;
            continue;
        }
        if (hi + 1 < hay.length && sameIsh(needle[ni], hay[hi + 1])) {
            hi += 2;
            ni += 1;
            matched += 1;
            continue;
        }
        if (ni + 1 < needle.length && sameIsh(needle[ni + 1], hay[hi])) {
            ni += 2;
            hi += 1;
            matched += 1;
            continue;
        }
        misses += 1;
        if (misses > Math.max(1, Math.floor((matched + 1) / 4))) {
            break;
        }
        ni += 1;
        hi += 1;
    }
    return { matched, usedHay: hi - hayStart };
}

export function matchAdvance(spoken, upcoming) {
    if (spoken.length < 2 || !upcoming.length) {
        return 0;
    }
    const window = spoken.slice(-24);
    let best = { advance: 0, matched: 0, hayStart: 99 };
    const maxSpokenStart = Math.min(8, Math.max(0, window.length - 2));
    const maxHayStart = Math.max(0, upcoming.length - 2);
    for (let spokenStart = 0; spokenStart <= maxSpokenStart; spokenStart += 1) {
        const needle = window.slice(spokenStart);
        if (needle.length < 2) {
            continue;
        }
        for (let hayStart = 0; hayStart <= maxHayStart; hayStart += 1) {
            const { matched, usedHay } = scoreRun(needle, upcoming, hayStart);
            if (matched < 2) {
                continue;
            }
            if (hayStart > 6 && matched < 3) {
                continue;
            }
            const advance = hayStart + usedHay;
            const betterMatch = matched > best.matched;
            const sameMatchCloser = matched === best.matched && hayStart < best.hayStart;
            const sameMatchFarther = matched === best.matched && hayStart === best.hayStart && advance > best.advance;
            if (betterMatch || sameMatchCloser || sameMatchFarther) {
                best = { advance, matched, hayStart };
            }
        }
    }
    return best.matched >= 2 ? best.advance : 0;
}

export function createMatcher(raw) {
    let paragraphs = parseScript(raw);
    let index = 0;
    let wordCursor = 0;
    let utteranceBase = 0;

    function allWords() {
        return paragraphs.flatMap((row) => row.words);
    }

    function paragraphForWord(cursor) {
        if (!paragraphs.length) {
            return 0;
        }
        const words = allWords();
        if (cursor >= words.length) {
            return paragraphs.length - 1;
        }
        for (let i = paragraphs.length - 1; i >= 0; i -= 1) {
            if (cursor >= paragraphs[i].wordStart) {
                return i;
            }
        }
        return 0;
    }

    function applySpoken(spoken) {
        const upcoming = allWords().slice(wordCursor, wordCursor + 80);
        const advance = matchAdvance(spoken, upcoming);
        if (advance <= 0) {
            return index;
        }
        wordCursor += advance;
        const current = paragraphs[index];
        const following = paragraphs[index + 1];
        if (current && following) {
            const into = wordCursor - current.wordStart;
            if (into >= current.words.length - 3 || (current.words.length >= 8 && into / current.words.length >= 0.7)) {
                wordCursor = Math.max(wordCursor, following.wordStart);
            }
        }
        const nextIndex = paragraphForWord(wordCursor);
        if (nextIndex > index) {
            index = nextIndex;
        }
        return index;
    }

    function goTo(next) {
        if (!paragraphs.length) {
            index = 0;
            wordCursor = 0;
            utteranceBase = 0;
            return 0;
        }
        index = Math.max(0, Math.min(paragraphs.length - 1, Number(next) || 0));
        wordCursor = paragraphs[index].wordStart;
        utteranceBase = wordCursor;
        return index;
    }

    return {
        get paragraphs() {
            return paragraphs;
        },
        get index() {
            return index;
        },
        get wordCursor() {
            return wordCursor;
        },
        reload(nextRaw) {
            paragraphs = parseScript(nextRaw);
            return goTo(0);
        },
        next() {
            return goTo(index + 1);
        },
        back() {
            return goTo(index - 1);
        },
        goTo,
        ingestPartial(text) {
            const kept = wordCursor;
            wordCursor = utteranceBase;
            applySpoken(normalizeWords(text));
            if (wordCursor < kept) {
                wordCursor = kept;
            }
            const nextIndex = paragraphForWord(wordCursor);
            if (nextIndex > index) {
                index = nextIndex;
            }
            return index;
        },
        ingest(text) {
            const kept = wordCursor;
            wordCursor = utteranceBase;
            applySpoken(normalizeWords(text));
            if (wordCursor < kept) {
                wordCursor = kept;
            }
            utteranceBase = wordCursor;
            const nextIndex = paragraphForWord(wordCursor);
            if (nextIndex > index) {
                index = nextIndex;
            }
            return index;
        },
    };
}
