import { mergeSources } from './sources';

export function emptyAssistant(turnId, id) {
    return {
        kind: 'assistant',
        finishReason: null,
        status: null,
        sources: [],
        id,
        turnId,
        text: '',
        pending: false,
        reasoning: '',
        reasoningStreaming: false,
        streaming: true,
        usage: null,
        durationMs: null,
        meta: null,
        structured: null,
    };
}

export function pendingAssistant(turnId) {
    return { ...emptyAssistant(turnId, pendingAssistantId(turnId)), pending: true };
}

export function pendingAssistantId(turnId) {
    return `${turnId}:pending`;
}

export function dropPendingAssistant(entries, turnId) {
    return entries.filter(
        (entry) => !(entry.kind === 'assistant' && entry.turnId === turnId && entry.pending),
    );
}

export function lastAssistantId(entries, turnId) {
    for (let index = entries.length - 1; index >= 0; index -= 1) {
        const entry = entries[index];

        if (entry.kind === 'assistant' && entry.turnId === turnId) {
            return entry.id;
        }
    }

    return null;
}

export function updateLastAssistant(entries, turnId, update) {
    const target = lastAssistantId(entries, turnId);

    if (target === null) {
        return entries;
    }

    return entries.map((entry) =>
        entry.kind === 'assistant' && entry.id === target ? update(entry) : entry,
    );
}

export function openAssistant(entries, turnId, id, overrides = {}) {
    const pendingId = pendingAssistantId(turnId);

    return addSources(entries.some((entry) => entry.kind === 'assistant' && entry.id === pendingId)
        ? entries.map((entry) =>
            entry.kind === 'assistant' && entry.id === pendingId
                ? { ...entry, id, pending: false, ...overrides }
                : entry,
        )
        : [...entries, { ...emptyAssistant(turnId, id), ...overrides }], turnId);
}

export function addSources(entries, turnId, incoming = []) {
    const sources = mergeSources(...entries.flatMap((entry) =>
        entry.kind === 'assistant' && entry.turnId === turnId ? [entry.sources] : []), incoming);

    if (sources.length === 0) {
        return entries;
    }

    const sourceId = `${turnId}:sources`;
    const target = lastAssistantId(entries, turnId) ?? sourceId;
    const current = entries.some((entry) => entry.id === target)
        ? entries : [...entries, emptyAssistant(turnId, target)];

    return current.flatMap((entry) => {
        if (entry.kind !== 'assistant' || entry.turnId !== turnId) {
            return [entry];
        }

        const updated = {
            ...entry,
            // A source footer must not remain a reusable loading placeholder across tool events.
            id: entry.id === pendingAssistantId(turnId) ? sourceId : entry.id,
            pending: false,
            sources: entry.id === target ? sources : [],
        };

        if (updated.id === sourceId && updated.sources.length === 0 && updated.text === ''
            && updated.reasoning === '' && !updated.reasoningStreaming
            && updated.structured === null && updated.usage === null) {
            return [];
        }

        return [updated];
    });
}

export function appendText(entries, turnId, blockId, delta) {
    const id = `${turnId}:${blockId}`;
    const pendingId = pendingAssistantId(turnId);
    const existing = entries.some((entry) => entry.kind === 'assistant' && entry.id === id);

    if (existing) {
        return entries.map((entry) =>
            entry.kind === 'assistant' && entry.id === id
                ? { ...entry, text: entry.text + delta }
                : entry,
        );
    }

    if (entries.some((entry) => entry.kind === 'assistant' && entry.id === pendingId)) {
        return entries.map((entry) =>
            entry.kind === 'assistant' && entry.id === pendingId
                ? { ...entry, id, pending: false, text: delta }
                : entry,
        );
    }

    return addSources([...entries, { ...emptyAssistant(turnId, id), text: delta }], turnId);
}

export function openReasoning(entries, turnId) {
    if (lastAssistantId(entries, turnId) !== null) {
        return updateLastAssistant(entries, turnId, (entry) => ({
            ...entry,
            pending: false,
            reasoningStreaming: true,
        }));
    }

    return openAssistant(entries, turnId, `${turnId}:reasoning`, { reasoningStreaming: true });
}

export function settleTurn(entries, turnId, messageId, usage, durationMs) {
    const target = lastAssistantId(entries, turnId);

    return entries.map((entry) => {
        if (entry.kind !== 'assistant' || entry.turnId !== turnId) {
            return entry;
        }

        return entry.id === target
            ? {
                ...entry,
                id: messageId ?? entry.id,
                pending: false,
                streaming: false,
                reasoningStreaming: false,
                usage,
                durationMs,
            }
            : { ...entry, pending: false, streaming: false, reasoningStreaming: false };
    });
}

export function stopStreaming(entries, turnId) {
    return entries
        .map((entry) =>
            entry.kind === 'assistant' && entry.turnId === turnId
                ? { ...entry, pending: false, streaming: false, reasoningStreaming: false }
                : entry,
        )
        .filter(
            (entry) =>
                entry.kind !== 'assistant'
                || entry.text !== ''
                || entry.reasoning !== ''
                || entry.structured !== null
                || entry.usage !== null
                || entry.sources.length > 0
                || entry.finishReason !== null,
        );
}

export function updateTool(entries, toolCallId, update) {
    return entries.map((entry) =>
        entry.kind === 'tool' && entry.id === toolCallId ? update(entry) : entry,
    );
}

export function failPendingTools(entries, message) {
    return entries.map((entry) =>
        entry.kind === 'tool' && entry.status === 'pending'
            ? { ...entry, status: 'error', error: entry.error ?? message }
            : entry,
    );
}

const PROVIDER_SUCCESS = ['completed', 'complete', 'result_received', 'done', 'succeeded'];
const PROVIDER_FAILED = ['failed', 'error', 'errored', 'incomplete', 'cancelled', 'canceled'];

export function normalizeProviderStatus(status) {
    const value = String(status).toLowerCase();

    if (PROVIDER_SUCCESS.includes(value)) {
        return 'success';
    }

    if (PROVIDER_FAILED.includes(value)) {
        return 'error';
    }

    return 'pending';
}

export function applyProviderTool(entries, event, provider, turnId) {
    const id = `${turnId}:${provider}:${event.item_id}`;
    const status = normalizeProviderStatus(event.status);
    const known = entries.some((entry) => entry.kind === 'tool' && entry.id === id);

    if (known) {
        return updateTool(entries, id, (entry) => ({
            ...entry,
            status,
            providerStatus: event.status,
            result: status === 'pending' ? entry.result : event.data,
        }));
    }

    return [
        ...entries,
        {
            kind: 'tool',
            id,
            type: 'provider_tool',
            name: typeof event.data?.name === 'string' ? event.data.name : event.type,
            provider,
            arguments: event.data,
            result: status === 'pending' ? null : event.data,
            status,
            providerStatus: event.status,
            error: null,
            durationMs: null,
        },
    ];
}

export function toToolEntry(invocation) {
    return {
        kind: 'tool',
        toolCallId: invocation.tool_call_id ?? null,
        id: invocation.id,
        type: invocation.type,
        name: invocation.name,
        provider: invocation.provider,
        arguments: invocation.arguments,
        result: invocation.result,
        status: invocation.status,
        providerStatus: invocation.provider_status,
        error: invocation.error,
        durationMs: invocation.duration_ms,
    };
}

export function toEntry(message) {
    if (message.role === 'user') {
        return {
            kind: 'user',
            id: message.id,
            content: message.content ?? '',
            attachments: message.attachments ?? [],
        };
    }

    if (message.role === 'error') {
        return {
            kind: 'error',
            id: message.id,
            message: message.content ?? 'The agent failed.',
            exceptionClass: message.metadata?.exception_class ?? null,
            stackTrace: message.metadata?.stack_trace ?? null,
            responseStatus: message.metadata?.response_status ?? null,
            responseBody: message.metadata?.response_body ?? null,
            recoverable: Boolean(message.metadata?.recoverable),
        };
    }

    return {
        kind: 'assistant',
        finishReason: message.finish_reason ?? null,
        status: message.status ?? 'completed',
        sources: mergeSources(message.sources ?? []),
        id: message.id,
        turnId: message.id,
        text: message.meta?.structured ? '' : (message.content ?? ''),
        reasoning: message.meta?.reasoning ?? '',
        pending: false,
        reasoningStreaming: false,
        streaming: false,
        usage: message.usage,
        durationMs: message.duration_ms,
        parts: message.parts ?? [],
        meta: message.meta,
        structured: message.meta?.structured ?? null,
    };
}

export function replay(conversation) {
    const tools = new Map(conversation.tool_invocations.map((tool) => [tool.id, tool]));

    return conversation.messages.flatMap((message) => replayMessage(message, tools));
}

export function replayMessage(message, tools) {
    if (message.role !== 'assistant') {
        return [toEntry(message)];
    }

    const entries = [];

    for (const part of message.parts ?? []) {
        const id = `${message.id}:${part.id}`;

        if (part.type === 'tool') {
            const tool = tools.get(part.tool_invocation_id);

            if (tool) {
                entries.push({ ...toToolEntry(tool), turnId: message.id });
            }
        } else if (part.type === 'notice') {
            entries.push({ kind: 'notice', id, message: part.message });
        } else {
            const last = entries.at(-1);

            if (part.type === 'text' && last?.kind === 'assistant' && last.text === '') {
                last.text = message.meta?.structured ? '' : part.text;
            } else {
                entries.push({
                    ...emptyAssistant(message.id, id),
                    streaming: false,
                    text: part.type === 'text' && !message.meta?.structured ? part.text : '',
                    reasoning: part.type === 'reasoning' ? part.text : '',
                });
            }
        }
    }

    if (!entries.some((entry) => entry.kind === 'assistant') && (message.usage || message.meta?.structured || message.content || message.sources?.length || message.finish_reason)) {
        entries.push({
            ...emptyAssistant(message.id, message.id),
            text: message.meta?.structured ? '' : (message.content ?? ''),
            streaming: false,
        });
    }

    return updateLastAssistant(entries, message.id, (entry) => ({
        ...entry,
        sources: mergeSources(message.sources ?? []),
        usage: message.usage,
        durationMs: message.duration_ms,
        finishReason: message.finish_reason ?? null,
        status: message.status,
        meta: message.meta,
        structured: message.meta?.structured ?? null,
    }));
}

export function completeTurn(entries, turnId, turn, resuming = false) {
    const kinds = entries.map((entry) => entry.kind);
    const user = resuming
        ? kinds.lastIndexOf('user')
        : entries.findIndex((entry) => entry.id === `${turnId}-user`);

    if (user < 0) {
        return entries;
    }

    const tools = new Map(turn.tool_invocations.map((tool) => [tool.id, tool]));

    return [
        ...entries.slice(0, user + 1),
        ...replayMessage(turn.message, tools),
        ...entries.slice(user + 1).filter((entry) => entry.kind === 'error'),
    ];
}

export function totalsOf(entries) {
    return entries.reduce(
        (totals, entry) => {
            if (entry.kind !== 'assistant' || !entry.usage) {
                return totals;
            }

            return {
                prompt: totals.prompt + (entry.usage.input_tokens ?? 0),
                completion: totals.completion + (entry.usage.output_tokens ?? 0),
            };
        },
        { prompt: 0, completion: 0 },
    );
}

export function pendingApproval(conversation) {
    const message = conversation.messages.find((candidate) => Boolean(candidate.approval));

    if (!message?.approval) {
        return null;
    }

    return { ...message.approval, messageId: message.id };
}

export function toolEntryId(entries, turnId, callId) {
    return entries.find(
        (entry) => entry.kind === 'tool' && entry.turnId === turnId && entry.toolCallId === callId,
    )?.id ?? `${turnId}:${callId}`;
}
