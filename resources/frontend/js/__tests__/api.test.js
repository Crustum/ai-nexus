import { afterEach, describe, expect, it, vi } from 'vitest';
import { getAttachmentFile, toQuery } from '../services/api';

describe('toQuery', () => {
    it('omits empty filters', () => {
        expect(toQuery({})).toBe('');
    });

    it('encodes search, status, sort and page', () => {
        expect(toQuery({ search: 'hoodie', status: 'error', sort: 'oldest', page: 2 })).toBe(
            'search=hoodie&status=error&sort=oldest&page=2',
        );
    });

    it('omits default sort and first page', () => {
        expect(toQuery({ sort: 'newest', page: 1 })).toBe('');
    });

    it('appends repeated agents and tools', () => {
        const query = toQuery({ agents: ['a', 'b'], tools: ['t'] });

        expect(query).toContain('agents%5B%5D=a');
        expect(query).toContain('agents%5B%5D=b');
        expect(query).toContain('tools%5B%5D=t');
    });
});

describe('getAttachmentFile', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('loads the attachment back into a file', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => ({
            ok: true,
            status: 200,
            blob: async () => new Blob(['bytes'], { type: 'image/png' }),
        })));

        const file = await getAttachmentFile({ name: 'sky.png', url: '/attachments/sky.png' });

        expect(file).toBeInstanceOf(File);
        expect(file.name).toBe('sky.png');
        expect(file.type).toBe('image/png');
    });

    it('throws with the status when the load fails', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 500 })));

        await expect(getAttachmentFile({ name: 'sky.png', url: '/attachments/sky.png' })).rejects.toThrow(
            'Could not load the attachment "sky.png" to retry (500).',
        );
    });
});
