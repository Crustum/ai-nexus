export function sourceUrl(url) {
    if (!/^https?:\/\//i.test(url) || hasUnsafeChars(url)) {
        return null;
    }

    try {
        const parsed = new URL(url);

        return parsed.hostname && !parsed.username && !parsed.password ? parsed : null;
    } catch {
        return null;
    }
}

function hasUnsafeChars(url) {
    for (const character of url) {
        const code = character.codePointAt(0);

        if (code <= 0x20 || code === 0x7f || character === '\\') {
            return true;
        }
    }

    return false;
}

export function mergeSources(...groups) {
    const sources = new Map();

    for (const source of groups.flat()) {
        if (!sourceUrl(source.url)) {
            continue;
        }

        const title = source.title?.trim() || null;
        const existing = sources.get(source.url);

        if (!existing) {
            sources.set(source.url, { url: source.url, title });
        } else if (!existing.title && title) {
            sources.set(source.url, { ...existing, title });
        }
    }

    return [...sources.values()];
}
