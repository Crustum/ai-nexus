import { describe, expect, it } from 'vitest';
import {
    addSources,
    appendText,
    applyProviderTool,
    completeTurn,
    failPendingTools,
    normalizeProviderStatus,
    openAssistant,
    pendingApproval,
    replay,
    replayMessage,
    stopStreaming,
    toolEntryId,
    totalsOf,
} from '../utils/chat';
import { mergeSources, sourceUrl } from '../utils/sources';

describe('appendText', () => {
    it('opens a new assistant entry on first delta', () => {
        const entries = appendText([], 't1', 'b1', 'hi');

        expect(entries).toHaveLength(1);
        expect(entries[0].text).toBe('hi');
    });

    it('appends to the same block', () => {
        const first = appendText([], 't1', 'b1', 'hi');
        const second = appendText(first, 't1', 'b1', ' there');

        expect(second).toHaveLength(1);
        expect(second[0].text).toBe('hi there');
    });
});

describe('provider tools', () => {
    it('normalizes statuses', () => {
        expect(normalizeProviderStatus('completed')).toBe('success');
        expect(normalizeProviderStatus('failed')).toBe('error');
        expect(normalizeProviderStatus('running')).toBe('pending');
    });

    it('opens a card on first event', () => {
        const entries = applyProviderTool([], { item_id: 'x', type: 'web_search', status: 'running', data: {} }, 'openai', 't1');

        expect(entries[0].status).toBe('pending');
        expect(entries[0].provider).toBe('openai');
        expect(entries[0].id).toBe('t1:openai:x');
    });

    it('keeps provider cards separate per turn and provider', () => {
        const first = applyProviderTool([], { item_id: 'same', type: 'web_search', status: 'completed', data: {} }, 'openai', 't1');
        const second = applyProviderTool(first, { item_id: 'same', type: 'web_search', status: 'started', data: {} }, 'anthropic', 't1');

        expect(second.filter((entry) => entry.kind === 'tool')).toHaveLength(2);
    });

    it('fails pending tools at end of stream', () => {
        const entries = failPendingTools(
            [{ kind: 'tool', id: 'x', status: 'pending', error: null }],
            'stopped',
        );

        expect(entries[0].status).toBe('error');
    });

    it('leaves paused tools alone when the run ends', () => {
        const entries = failPendingTools(
            [{ kind: 'tool', id: 'x', status: 'paused', error: null }],
            'stopped',
        );

        expect(entries[0].status).toBe('paused');
    });

    it('keeps tool-only turns with usage when the stream stops', () => {
        const entries = stopStreaming(
            [{ kind: 'assistant', turnId: 't1', text: '', reasoning: '', structured: null, usage: { input_tokens: 1 } }],
            't1',
        );

        expect(entries).toHaveLength(1);
    });
});

describe('replay', () => {
    it('replays text and tool parts in order', () => {
        const entries = replay({
            messages: [{
                id: 'm1', role: 'assistant', status: 'completed', content: 'Hi',
                parts: [
                    { id: 'part-0', type: 'text', text: 'Hi' },
                    { id: 'part-1', type: 'tool', tool_invocation_id: 't1' },
                ],
                usage: null, duration_ms: null, meta: null,
            }],
            tool_invocations: [{
                id: 't1', type: 'tool', name: 'T', provider: null, arguments: {}, result: null,
                status: 'success', provider_status: null, error: null, duration_ms: null,
            }],
        });

        expect(entries.map((entry) => entry.kind)).toEqual(['assistant', 'tool']);
        expect(entries[0].text).toBe('Hi');
    });

    it('rebuilds a finished turn from the server snapshot', () => {
        const entries = completeTurn(
            [{ kind: 'user', id: 'turn-1-user', content: 'hi' }],
            'turn-1',
            {
                message: {
                    id: 'm1', role: 'assistant', status: 'paused', content: '',
                    parts: [
                        { id: 'part-0', type: 'tool', tool_invocation_id: 't1' },
                        { id: 'part-1', type: 'notice', message: 'Approval required.' },
                    ],
                    usage: null, duration_ms: null, meta: null,
                },
                tool_invocations: [{
                    id: 't1', type: 'tool', name: 'T', provider: null, arguments: {}, result: null,
                    status: 'paused', provider_status: null, error: null, duration_ms: null,
                }],
            },
        );

        expect(entries.map((entry) => entry.kind)).toEqual(['user', 'tool', 'notice']);
        expect(entries[1].status).toBe('paused');
    });

    it('drops unknown tool parts without breaking the thread', () => {
        const entries = replayMessage({
            id: 'm1', role: 'assistant', status: 'completed', content: 'Hi',
            parts: [{ id: 'part-0', type: 'tool', tool_invocation_id: 'missing' }],
            usage: { input_tokens: 1 }, duration_ms: null, meta: null,
        }, new Map());

        expect(entries.map((entry) => entry.kind)).toEqual(['assistant']);
        expect(entries[0].text).toBe('Hi');
    });
});

describe('totalsOf', () => {
    it('sums usage across turns', () => {
        expect(
            totalsOf([{ kind: 'assistant', usage: { input_tokens: 2, output_tokens: 3 } }]),
        ).toEqual({ prompt: 2, completion: 3 });
    });
});

describe('sources', () => {
    it('merges exact URLs in first seen order while enriching missing titles', () => {
        expect(mergeSources(
            [{ url: 'https://example.com/a', title: '  ' }, { url: 'https://example.com/b', title: 'Second' }],
            [{ url: 'https://example.com/a', title: 'First' }, { url: 'https://example.com/a', title: 'Replacement' }],
        )).toEqual([
            { url: 'https://example.com/a', title: 'First' },
            { url: 'https://example.com/b', title: 'Second' },
        ]);
    });

    it('rejects unsafe URLs', () => {
        expect(sourceUrl('javascript:alert(1)')).toBeNull();
        expect(sourceUrl('https://user:pass@example.com')).toBeNull();
        expect(sourceUrl('https://example.com/guide')?.hostname).toBe('example.com');
    });

    it('attaches streamed sources to the last assistant entry in order', () => {
        const started = appendText([], 't1', 'b1', 'hi');
        const sourced = addSources(started, 't1', [{ url: 'https://example.com/a', title: 'A' }]);

        expect(sourced).toHaveLength(1);
        expect(sourced[0].sources).toEqual([{ url: 'https://example.com/a', title: 'A' }]);
    });

    it('opens an empty assistant entry for source-first streams in chronological order', () => {
        const entries = addSources([], 't1', [{ url: 'https://example.com/a', title: null }]);

        expect(entries).toHaveLength(1);
        expect(entries[0].turnId).toBe('t1');
        expect(entries[0].sources).toEqual([{ url: 'https://example.com/a', title: null }]);
    });

    it('collects sources through approval continuation without duplicating turns', () => {
        const first = addSources([], 't1', [{ url: 'https://example.com/first', title: 'First source' }]);
        const merged = addSources(first, 't1', [{ url: 'https://example.com/next', title: 'Next source' }]);

        expect(merged.filter((entry) => entry.kind === 'assistant')).toHaveLength(1);
        expect(merged[0].sources).toEqual([
            { url: 'https://example.com/first', title: 'First source' },
            { url: 'https://example.com/next', title: 'Next source' },
        ]);
    });

    it('keeps citation-only turns alive on stop', () => {
        const entries = stopStreaming(
            [{ kind: 'assistant', id: 't1:sources', turnId: 't1', text: '', reasoning: '', reasoningStreaming: false, structured: null, usage: null, sources: [{ url: 'https://example.com/a', title: null }] }],
            't1',
        );

        expect(entries).toHaveLength(1);
    });

    it('replays sources and the terminal reason from the server snapshot', () => {
        const entries = replayMessage({
            id: 'm1', role: 'assistant', status: 'completed', content: 'Hi', finish_reason: 'length',
            sources: [{ url: 'https://example.com/a', title: 'A' }],
            parts: [{ id: 'part-0', type: 'text', text: 'Hi' }],
            usage: null, duration_ms: null, meta: null,
        }, new Map());

        expect(entries[0].sources).toEqual([{ url: 'https://example.com/a', title: 'A' }]);
        expect(entries[0].finishReason).toBe('length');
        expect(entries[0].status).toBe('completed');
    });

    it('creates an assistant row for reason-only turns', () => {
        const entries = replayMessage({
            id: 'm1', role: 'assistant', status: 'completed', content: '', finish_reason: 'cancelled',
            sources: [], parts: [], usage: null, duration_ms: null, meta: null,
        }, new Map());

        expect(entries).toHaveLength(1);
        expect(entries[0].finishReason).toBe('cancelled');
    });

    it('drops empty source placeholders once text arrives through openAssistant', () => {
        const sourced = addSources([], 't1', [{ url: 'https://example.com/a', title: null }]);
        const opened = openAssistant(sourced, 't1', 't1:b1', {});

        expect(opened.filter((entry) => entry.kind === 'assistant')).toHaveLength(1);
    });
});

describe('approvals', () => {
    it('reads the pending checkpoint from a reloaded conversation', () => {
        const approval = pendingApproval({
            messages: [
                { id: 'm1', approval: null },
                { id: 'm2', approval: { state: 'pending', revision: 'r1', requests: [{ id: 'c1' }] } },
            ],
        });

        expect(approval).toEqual({
            state: 'pending', revision: 'r1', requests: [{ id: 'c1' }], messageId: 'm2',
        });
        expect(pendingApproval({ messages: [{ id: 'm1', approval: null }] })).toBeNull();
    });

    it('finds replayed tool cards by call id within the resumed turn', () => {
        const entries = [
            { kind: 'tool', id: 'db-id', turnId: 'm1', toolCallId: 'c1' },
            { kind: 'tool', id: 'db-other', turnId: 'm1', toolCallId: 'c2' },
        ];

        expect(toolEntryId(entries, 'm1', 'c1')).toBe('db-id');
        expect(toolEntryId(entries, 'm1', 'missing')).toBe('m1:missing');
    });

    it('keeps model call ids distinct across identical approved calls', () => {
        expect(toolEntryId([{ kind: 'tool', id: 'db-1', turnId: 'm1', toolCallId: 'c1' }], 'm1', 'c1')).toBe('db-1');
    });

    it('completes a resumed turn against the last user entry', () => {
        const turn = {
            message: {
                id: 'm1', role: 'assistant', status: 'completed', content: 'Done',
                parts: [], usage: null, duration_ms: null, meta: null, approval: null,
            },
            tool_invocations: [],
        };

        const entries = completeTurn(
            [
                { kind: 'user', id: 'turn-1-user', content: 'First' },
                { kind: 'tool', id: 'db-1', turnId: 'm1', toolCallId: 'c1', status: 'pending' },
            ],
            'm1',
            turn,
            true,
        );

        expect(entries.map((entry) => entry.kind)).toEqual(['user', 'assistant']);
        expect(entries.at(-1).text).toBe('Done');
    });

    it('replays tool cards with their turn and call identity', () => {
        const entries = replayMessage(
            {
                id: 'm1', role: 'assistant', status: 'paused', content: '',
                parts: [{ id: 'part-0', type: 'tool', tool_invocation_id: 't1' }],
                usage: null, duration_ms: null, meta: null,
            },
            new Map([['t1', {
                id: 't1', tool_call_id: 'c1', type: 'tool', name: 'T', provider: null,
                arguments: {}, result: null, status: 'paused', provider_status: null, error: null, duration_ms: null,
            }]]),
        );

        expect(entries[0].turnId).toBe('m1');
        expect(entries[0].toolCallId).toBe('c1');
    });
});
