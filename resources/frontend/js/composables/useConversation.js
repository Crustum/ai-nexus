import { onBeforeUnmount, ref, watch } from 'vue';
import { deleteConversation, getAttachmentFile, getConversation } from '../services/api';
import { streamChat } from './useChatStream';
import {
    addSources,
    appendText,
    applyProviderTool,
    completeTurn,
    dropPendingAssistant,
    failPendingTools,
    openAssistant,
    openReasoning,
    pendingApproval,
    pendingAssistant,
    replay,
    settleTurn,
    stopStreaming,
    toolEntryId,
    totalsOf,
    updateLastAssistant,
    updateTool,
} from '../utils/chat';

export function useConversation(slugRef, conversationIdRef) {
    const entries = ref([]);
    const approval = ref(null);
    const approvalError = ref(null);
    const sending = ref(false);
    const loading = ref(false);
    const totals = ref({ prompt: 0, completion: 0 });

    let abort = null;
    let loadAbort = null;
    let loaded = null;
    let provider = null;
    let loadToken = 0;

    function syncTotals() {
        totals.value = totalsOf(entries.value);
    }

    function reset() {
        abort?.abort();
        entries.value = [];
        approval.value = null;
        approvalError.value = null;
        loaded = null;
        provider = null;
        syncTotals();
    }

    async function clear() {
        abort?.abort();

        if (conversationIdRef.value) {
            await deleteConversation(conversationIdRef.value).catch(() => {});
        }

        entries.value = [];
        approval.value = null;
        approvalError.value = null;
        loaded = null;
        syncTotals();
    }

    async function loadThread(id) {
        loadAbort?.abort();

        if (!id) {
            abort?.abort();
            entries.value = [];
            approval.value = null;
            approvalError.value = null;
            loaded = null;
            syncTotals();

            return;
        }

        if (loaded === id) {
            return;
        }

        abort?.abort();

        const token = ++loadToken;
        const controller = new AbortController();

        loadAbort = controller;
        loading.value = true;

        try {
            const conversation = await getConversation(id, controller.signal);

            if (token !== loadToken || controller.signal.aborted) {
                return;
            }

            loaded = conversation.id;
            entries.value = replay(conversation);
            approval.value = pendingApproval(conversation);
            syncTotals();
        } catch {
        } finally {
            if (token === loadToken) {
                loading.value = false;
            }
        }
    }

    async function send(message, onConversation, options = {}) {
        const slug = slugRef.value;
        const files = options.files ?? [];
        const conversationId = conversationIdRef.value;

        if (!slug || loading.value || sending.value || abort || (!options.approval && (approval.value || (message.trim() === '' && files.length === 0)))) {
            return;
        }

        const controller = new AbortController();

        abort = controller;
        sending.value = true;
        approvalError.value = null;

        const turnId = options.approval?.messageId ?? `turn-${Date.now()}`;

        if (options.approval) {
            approval.value = approval.value ? { ...approval.value, state: 'running' } : null;
            entries.value = entries.value.map((entry) =>
                entry.kind === 'tool' && entry.turnId === turnId && entry.toolCallId && options.approval.decisions[entry.toolCallId] === 'approve'
                    ? { ...entry, status: 'pending' } : entry,
            );
        } else {
            entries.value = [
                ...entries.value,
                {
                    kind: 'user',
                    id: `${turnId}-user`,
                    content: message,
                    attachments: files.map((file) => ({ type: file.type, name: file.name, url: URL.createObjectURL(file) })),
                },
                pendingAssistant(turnId),
            ];
        }

        syncTotals();

        try {
            await streamChat(
                slug,
                { message, conversation_id: conversationId, model: options.model, files, approval: options.approval },
                {
                    onConversation: (id) => {
                        loaded = id;
                        onConversation(id);
                    },
                    onTextDelta: (blockId, delta) => {
                        entries.value = appendText(entries.value, turnId, blockId, delta);
                        syncTotals();
                    },
                    onStructured: (data) => {
                        const opened = openAssistant(entries.value, turnId, `${turnId}:structured`);

                        entries.value = updateLastAssistant(opened, turnId, (entry) => ({ ...entry, structured: data }));
                        syncTotals();
                    },
                    onToolInput: (toolCallId, name, input) => {
                        entries.value = [
                            ...dropPendingAssistant(entries.value, turnId),
                            {
                                kind: 'tool', id: `${turnId}:${toolCallId}`, turnId, toolCallId, type: 'tool', name, provider: null,
                                arguments: input, result: null, status: 'pending',
                                providerStatus: null, error: null, durationMs: null,
                            },
                        ];
                    },
                    onToolOutput: (toolCallId, output) => {
                        entries.value = updateTool(dropPendingAssistant(entries.value, turnId), toolEntryId(entries.value, turnId, toolCallId), (entry) => ({
                            ...entry, status: 'success', result: output,
                        }));
                    },
                    onToolError: (toolCallId, errorText) => {
                        entries.value = updateTool(dropPendingAssistant(entries.value, turnId), toolEntryId(entries.value, turnId, toolCallId), (entry) => ({
                            ...entry, status: 'error', error: errorText,
                        }));
                    },
                    onToolDenied: (toolCallId) => {
                        entries.value = updateTool(entries.value, toolEntryId(entries.value, turnId, toolCallId), (entry) => ({
                            ...entry, status: 'denied',
                        }));
                    },
                    onApproval: (toolCallId) => {
                        entries.value = updateTool(entries.value, toolEntryId(entries.value, turnId, toolCallId), (entry) => ({
                            ...entry, status: 'paused',
                        }));
                    },
                    onProvider: (name) => {
                        provider = name;
                    },
                    onProviderTool: (event) => {
                        entries.value = applyProviderTool(dropPendingAssistant(entries.value, turnId), event, event.provider ?? provider, turnId);
                    },
                    onReasoningStart: () => {
                        entries.value = openReasoning(entries.value, turnId);
                    },
                    onReasoningDelta: (delta) => {
                        entries.value = updateLastAssistant(openReasoning(entries.value, turnId), turnId, (entry) => ({
                            ...entry, reasoning: entry.reasoning + delta,
                        }));
                    },
                    onReasoningEnd: () => {
                        entries.value = updateLastAssistant(entries.value, turnId, (entry) => ({
                            ...entry, reasoningStreaming: false,
                        }));
                    },
                    onNotice: (notice) => {
                        entries.value = [
                            ...dropPendingAssistant(entries.value, turnId),
                            { kind: 'notice', id: `${turnId}-notice-${entries.value.length}`, message: notice },
                        ];
                    },
                    onSource: (source) => {
                        entries.value = addSources(entries.value, turnId, [source]);
                    },
                    onPart: () => {},
                    onError: (chatError) => {
                        entries.value = [
                            ...failPendingTools(dropPendingAssistant(entries.value, turnId), chatError.message),
                            {
                                kind: 'error', id: chatError.messageId || `${turnId}-error-${entries.value.length}`,
                                message: chatError.message, exceptionClass: chatError.exceptionClass,
                                stackTrace: chatError.stackTrace, responseStatus: chatError.responseStatus,
                                responseBody: chatError.responseBody, recoverable: chatError.recoverable,
                            },
                        ];
                    },
                    onFinish: (assistantMessageId, usage, durationMs, turn) => {
                        approval.value = turn?.message?.approval
                            ? { ...turn.message.approval, messageId: turn.message.id }
                            : null;
                        entries.value = turn
                            ? completeTurn(entries.value, turnId, turn, Boolean(options.approval))
                            : settleTurn(entries.value, turnId, assistantMessageId, usage, durationMs);
                        syncTotals();
                    },
                },
                controller.signal,
            );
        } catch (cause) {
            if (!controller.signal.aborted && options.approval && conversationId) {
                approvalError.value = cause instanceof Error ? cause.message : 'The approval request failed.';

                const saved = await getConversation(conversationId, controller.signal).catch(() => null);

                if (saved) {
                    entries.value = replay(saved);
                    approval.value = pendingApproval(saved);
                }
            } else if (!controller.signal.aborted) {
                entries.value = [
                    ...dropPendingAssistant(entries.value, turnId),
                    {
                        kind: 'error', id: `${turnId}-transport`,
                        message: cause instanceof Error ? cause.message : 'The request failed.',
                        exceptionClass: null, stackTrace: null, responseStatus: null,
                        responseBody: null, recoverable: false,
                    },
                ];
            }
        } finally {
            entries.value = stopStreaming(entries.value, turnId);
            entries.value = failPendingTools(entries.value, 'The run ended before this tool returned.');
            syncTotals();
            sending.value = false;
            abort = null;
        }
    }

    async function retry(errorId, onConversation, model) {
        const index = entries.value.findIndex((entry) => entry.id === errorId);
        const user = entries.value.slice(0, Math.max(index, 0)).reverse().find((entry) => entry.kind === 'user');

        if (!slugRef.value || !user || loading.value || sending.value || abort || approval.value) {
            return;
        }

        // Starting over or switching agents/conversations cancels the download instead of sending to the new thread.
        const controller = new AbortController();

        abort = controller;
        sending.value = true;

        let files;

        try {
            files = await Promise.all((user.attachments ?? []).map((attachment) => getAttachmentFile(attachment, controller.signal)));
        } catch (cause) {
            if (controller.signal.aborted) {
                return;
            }

            const at = entries.value.findIndex((entry) => entry.id === errorId);
            const entry = {
                kind: 'error',
                id: `${errorId}-retry-${entries.value.length}`,
                message: cause instanceof Error ? cause.message : 'Could not load the attachments to retry.',
                exceptionClass: null,
                stackTrace: null,
                responseStatus: null,
                responseBody: null,
                recoverable: false,
            };

            entries.value = at < 0
                ? [...entries.value, entry]
                : [...entries.value.slice(0, at + 1), entry, ...entries.value.slice(at + 1)];

            return;
        } finally {
            sending.value = false;
            abort = null;
        }

        await send(user.content, onConversation, { files, model });
    }

    watch(() => slugRef.value, () => {
        abort?.abort();
        loadAbort?.abort();
        loadToken += 1;
        entries.value = [];
        approval.value = null;
        approvalError.value = null;
        loaded = null;
        provider = null;
        syncTotals();

        if (conversationIdRef.value) {
            loadThread(conversationIdRef.value);
        }
    });

    watch(() => conversationIdRef.value, (id) => {
        loadThread(id);
    }, { immediate: true });

    onBeforeUnmount(() => {
        abort?.abort();
        loadAbort?.abort();
    });

    return { entries, approval, approvalError, sending, loading, send, retry, reset, clear, totals };
}
