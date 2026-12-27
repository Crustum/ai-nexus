import { describe, expect, it } from 'vitest';
import { dispatch, toChatError } from '../composables/useChatStream';

describe('dispatch', () => {
    it('announces the conversation on data-ai-nexus-start', () => {
        let seen = null;

        dispatch(
            { type: 'data-ai-nexus-start', data: { conversationId: 'c1', userMessageId: 'm1' } },
            { onConversation: (id, messageId) => { seen = [id, messageId]; } },
        );

        expect(seen).toEqual(['c1', 'm1']);
    });

    it('routes text deltas with block id', () => {
        let seen = null;

        dispatch({ type: 'text-delta', id: 'b1', delta: 'hi' }, { onTextDelta: (id, delta) => { seen = [id, delta]; } });

        expect(seen).toEqual(['b1', 'hi']);
    });

    it('routes tool input and output', () => {
        const calls = [];

        dispatch(
            { type: 'tool-input-available', toolCallId: 'call_1', toolName: 'Search', input: { q: 'x' } },
            { onToolInput: (id, name, input) => calls.push(['in', id, name, input]) },
        );
        dispatch(
            { type: 'tool-output-available', toolCallId: 'call_1', output: 'ok' },
            { onToolOutput: (id, output) => calls.push(['out', id, output]) },
        );
        dispatch(
            { type: 'tool-output-available', toolCallId: 'call_1', output: 'partial', preliminary: true },
            { onToolOutput: (id, output) => calls.push(['out', id, output]) },
        );

        expect(calls).toEqual([
            ['in', 'call_1', 'Search', { q: 'x' }],
            ['out', 'call_1', 'ok'],
        ]);
    });

    it('finishes with usage and the completed turn on data-ai-nexus-end', () => {
        let seen = null;
        const usage = { input_tokens: 1, output_tokens: 2 };
        const turn = { message: { id: 'a1' }, tool_invocations: [] };

        dispatch(
            { type: 'data-ai-nexus-end', data: { assistantMessageId: 'a1', usage, durationMs: 5, turn } },
            { onFinish: (id, u, ms, t) => { seen = [id, u, ms, t]; } },
        );

        expect(seen).toEqual(['a1', usage, 5, turn]);
    });

    it('ignores stream lifecycle markers', () => {
        let seen = null;
        const handlers = { onPart: (part) => { seen = part; } };

        dispatch({ type: 'start' }, handlers);
        dispatch({ type: 'text-start' }, handlers);
        dispatch({ type: 'text-end' }, handlers);

        expect(seen).toBeNull();
    });

    it('passes unknown parts through', () => {
        let seen = null;

        dispatch({ type: 'some-future-part' }, { onPart: (part) => { seen = part; } });

        expect(seen).toEqual({ type: 'some-future-part' });
    });

    it('finishes on bare finish with usage', () => {
        let seen = null;
        const usage = { input_tokens: 3, output_tokens: 4 };

        dispatch(
            { type: 'finish', usage },
            { onFinish: (id, u, ms) => { seen = [id, u, ms]; } },
        );

        expect(seen).toEqual([null, usage, null]);
    });

    it('builds chat errors', () => {
        expect(toChatError({ type: 'error', errorText: 'bad', data: {} }).message).toBe('bad');
    });

    it('routes approval requests and denials', () => {
        const seen = [];

        dispatch(
            { type: 'tool-approval-request', toolCallId: 'c1', approvalId: 'c1', reason: 'Need ok.' },
            { onApproval: (id) => seen.push(['approval', id]) },
        );
        dispatch(
            { type: 'tool-output-denied', toolCallId: 'c1' },
            { onToolDenied: (id) => seen.push(['denied', id]) },
        );
        dispatch({ type: 'data-ai-nexus-resume', data: { assistantMessageId: 'm1' } }, {});

        expect(seen).toEqual([['approval', 'c1'], ['denied', 'c1']]);
    });

    it('routes source-url parts as normalized sources', () => {
        let seen = null;

        dispatch(
            { type: 'source-url', sourceId: 'https://example.com/a', url: 'https://example.com/a', title: 'A' },
            { onSource: (source) => { seen = source; } },
        );

        expect(seen).toEqual({ url: 'https://example.com/a', title: 'A' });
    });

    it('routes source-url parts without titles as untitled sources', () => {
        let seen = null;

        dispatch(
            { type: 'source-url', sourceId: 'https://example.com/a', url: 'https://example.com/a' },
            { onSource: (source) => { seen = source; } },
        );

        expect(seen).toEqual({ url: 'https://example.com/a', title: null });
    });
});

