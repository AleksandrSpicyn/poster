import vue from '@vitejs/plugin-vue';
import assert from 'node:assert/strict';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { ZiggyVue } from 'ziggy-js';

test('голос можно прослушать в утверждённой версии и создать пробу в последнем черновике', async () => {
    const server = await createServer({
        configFile: false,
        plugins: [vue()],
        server: { middlewareMode: true, hmr: false },
        resolve: { alias: { '@': fileURLToPath(new URL('../../resources/js', import.meta.url)) } },
    });

    try {
        const { default: Card } = await server.ssrLoadModule('/resources/js/components/characters/CharacterRevisionCard.vue');
        const revision = {
            id: 2,
            number: 2,
            appearance: {},
            voice: {},
            lock_version: 3,
            voice_sample: { id: 7, url: '/voice.wav' },
        };
        for (const [status, latestRevision, archived, canPreview] of [
            ['approved', true, false, false],
            ['approved', false, false, false],
            ['draft', true, false, true],
            ['draft', false, false, false],
            ['draft', true, true, false],
        ]) {
            const app = createSSRApp(Card, {
                revision: { ...revision, status },
                approvedRevision: { ...revision, id: status === 'approved' ? revision.id : 1, status: 'approved' },
                params: { project: 1, series: 1, character: 1 },
                archived,
                latestRevision,
                speechVoices: {},
                referenceViews: {},
            }).use(ZiggyVue, { url: 'http://localhost', routes: {}, defaults: {} });
            const html = await renderToString(app);
            assert.match(html, /<audio[^>]+src="\/voice.wav"/);
            assert.equal(html.includes('Голосовая проба'), canPreview);
            if (status === 'approved' || archived) {
                assert.doesNotMatch(html, /type="file"|Заменить образец голоса|Тип референса|Сохранить версию/);
            }
        }
    } finally {
        await server.close();
    }
});
