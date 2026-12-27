import { effectScope, nextTick, ref } from 'vue';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
    getAttachmentFile: vi.fn(),
    streamChat: vi.fn(),
}));

vi.mock('../services/api', () => ({
    deleteConversation: vi.fn(),
    getAttachmentFile: mocks.getAttachmentFile,
    getConversation: vi.fn(),
}));

vi.mock('../composables/useChatStream', () => ({
    streamChat: mocks.streamChat,
}));

import { useConversation } from '../composables/useConversation';

const attachment = { type: 'image/png', name: 'sky.png', url: '/ai_nexus/api/attachments/m1/0' };
const userEntry = { kind: 'user', id: 't1-user', content: 'What is in this picture?', attachments: [attachment] };
const errorEntry = {
    kind: 'error', id: 'err-1', message: 'Provider unavailable.', exceptionClass: 'RuntimeException',
    stackTrace: null, responseStatus: null, responseBody: null, recoverable: false,
};

function setup() {
    const scope = effectScope();
    const slug = ref('support-agent');
    const conversationId = ref(null);
    const conversation = scope.run(() => useConversation(slug, conversationId));

    return { scope, slug, conversationId, ...conversation };
}

beforeEach(() => {
    vi.clearAllMocks();
    URL.createObjectURL = vi.fn(() => 'blob:mock');
    mocks.streamChat.mockImplementation(async (slug, body, handlers) => {
        handlers.onConversation('conv-1');
    });
});

describe('useConversation retry', () => {
    it('resends the failed user message with its re-downloaded attachments', async () => {
        const file = new File(['bytes'], 'sky.png', { type: 'image/png' });
        mocks.getAttachmentFile.mockResolvedValue(file);
        const { scope, entries, retry } = setup();
        entries.value = [userEntry, errorEntry];

        try {
            await retry('err-1', () => {}, null);

            expect(mocks.getAttachmentFile).toHaveBeenCalledWith(attachment, expect.any(AbortSignal));
            expect(mocks.streamChat).toHaveBeenCalledTimes(1);
            expect(mocks.streamChat.mock.calls[0][1]).toMatchObject({
                message: 'What is in this picture?',
                files: [file],
            });
            expect(entries.value.filter((entry) => entry.kind === 'user')).toHaveLength(2);
        } finally {
            scope.stop();
        }
    });

    it('inserts the download failure right after the original error card', async () => {
        mocks.getAttachmentFile.mockRejectedValue(new Error('Could not load the attachment "sky.png" to retry (500).'));
        const { scope, entries, retry } = setup();
        const followUp = { kind: 'assistant', id: 'a2', content: 'Follow-up answer.' };
        entries.value = [userEntry, errorEntry, followUp];

        try {
            await retry('err-1', () => {}, null);

            expect(mocks.streamChat).not.toHaveBeenCalled();
            expect(entries.value).toHaveLength(4);
            expect(entries.value[1].id).toBe('err-1');
            expect(entries.value[2]).toMatchObject({
                kind: 'error',
                message: 'Could not load the attachment "sky.png" to retry (500).',
                recoverable: false,
            });
            expect(entries.value[3].id).toBe('a2');
        } finally {
            scope.stop();
        }
    });

    it('sends nothing when an agent switch aborts the download mid-retry', async () => {
        mocks.getAttachmentFile.mockImplementation((item, signal) => new Promise((resolve, reject) => {
            signal.addEventListener('abort', () => {
                const error = new Error('aborted');
                error.name = 'AbortError';
                reject(error);
            });
        }));
        const { scope, slug, entries, retry } = setup();
        entries.value = [userEntry, errorEntry];

        try {
            const pending = retry('err-1', () => {}, null);
            slug.value = 'other-agent';
            await nextTick();
            await pending;

            expect(mocks.streamChat).not.toHaveBeenCalled();
        } finally {
            scope.stop();
        }
    });

    it('does nothing while another turn is sending', async () => {
        const { scope, sending, retry } = setup();
        sending.value = true;

        try {
            await retry('err-1', () => {}, null);

            expect(mocks.getAttachmentFile).not.toHaveBeenCalled();
            expect(mocks.streamChat).not.toHaveBeenCalled();
        } finally {
            scope.stop();
        }
    });

    it('does nothing when no user message precedes the error card', async () => {
        const { scope, entries, retry } = setup();
        entries.value = [errorEntry];

        try {
            await retry('err-1', () => {}, null);

            expect(mocks.getAttachmentFile).not.toHaveBeenCalled();
            expect(mocks.streamChat).not.toHaveBeenCalled();
        } finally {
            scope.stop();
        }
    });
});
