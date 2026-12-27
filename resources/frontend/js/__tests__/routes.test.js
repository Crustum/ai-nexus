import { mount } from '@vue/test-utils';
import { readFileSync } from 'fs';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';
import { describe, expect, it } from 'vitest';
import { createMemoryHistory, createRouter } from 'vue-router';
import Routes from '../routes';

const root = dirname(fileURLToPath(import.meta.url));
const sidebarSource = readFileSync(resolve(root, '../components/Sidebar.vue'), 'utf8');

const sidebar = [...sidebarSource.matchAll(/to="(\/[^"]*)"/g)].map((match) => match[1]);

function makeRouter() {
    return createRouter({ history: createMemoryHistory(), routes: Routes });
}

async function activeLinksAt(path) {
    const router = makeRouter();

    await router.push(path);
    await router.isReady();

    const wrapper = mount(
        {
            template: `<div>
                <router-link v-for="link in sidebar" :key="link" :to="link" active-class="active">{{ link }}</router-link>
            </div>`,
            data: () => ({ sidebar }),
        },
        { global: { plugins: [router] } },
    );

    return wrapper.findAll('a.active').map((link) => link.text());
}

describe('routes', () => {
    it('exposes discovery, playground and history', () => {
        const paths = Routes.map((route) => route.path);

        expect(paths).toContain('/');
        expect(paths).toContain('/history');
        expect(paths).toContain('/playground/:agent?');
    });

    it('reads the sidebar links from Sidebar.vue', () => {
        expect(sidebar).toContain('/');
        expect(sidebar).toContain('/history');
    });

    it('marks only the matching sidebar link active on a list screen', async () => {
        for (const link of sidebar) {
            expect(await activeLinksAt(link)).toEqual([link]);
        }
    });

    it('keeps no sidebar link active on playground screens', async () => {
        expect(await activeLinksAt('/playground/demo')).toEqual([]);
    });

    it('resolves the named routes', () => {
        const router = makeRouter();

        expect(router.resolve({ name: 'discovery' }).path).toBe('/');
        expect(router.resolve({ name: 'history' }).path).toBe('/history');
        expect(router.resolve({ name: 'playground', params: { agent: 'demo' } }).path).toBe('/playground/demo');
        expect(router.resolve({ name: 'playground', params: { agent: 'demo' }, query: { c: '1' } }).fullPath).toBe(
            '/playground/demo?c=1',
        );
    });
});
