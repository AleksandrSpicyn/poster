import vue from '@vitejs/plugin-vue';
import assert from 'node:assert/strict';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';

test('редактор показывает авторскую подачу отдельно от слов и открывает старую реплику без ремарки', async () => {
    const server = await createServer({
        configFile: false,
        plugins: [vue()],
        server: { middlewareMode: true, hmr: false },
        resolve: { alias: { '@': fileURLToPath(new URL('../../resources/js', import.meta.url)) } },
    });
    try {
        const { default: Fields } = await server.ssrLoadModule('/resources/js/components/episodes/ShotScriptFields.vue');
        const html = await renderToString(
            createSSRApp(Fields, {
                modelValue: {
                    action: 'Закрывает дверь',
                    camera: 'Средний план',
                    duration_ms: 7000,
                    transition_mode: 'new_scene',
                    dialogue: [
                        { character_id: 47, text: 'Long shift.', delivery: 'Quiet on the last word.' },
                        { character_id: 47, text: 'Another night.' },
                    ],
                },
                sceneIndex: 0,
                shotIndex: 0,
                disabled: false,
                recoveringLine: '',
                connected: true,
                subscribed: true,
                draftStored: false,
                transitions: { new_scene: 'Новая сцена' },
                sources: [],
                speakers: [{ id: 108, character_id: 47, character_name: 'Erven' }],
                errors: {},
            }),
        );
        const previews = [...html.matchAll(/<code>([^<]+)<\/code>/g)].map(([, json]) => JSON.parse(json.replaceAll('&quot;', '"')));
        assert.deepEqual(previews, [
            { character: 'Erven', text: 'Long shift.', delivery: 'Quiet on the last word.' },
            { character: 'Erven', text: 'Another night.', delivery: null },
        ]);
        const cues = [...html.matchAll(/<textarea[^>]*-delivery"[^>]*>/g)].map(([tag]) => tag);
        assert.equal(cues.length, 2);
        for (const cue of cues) {
            assert.match(cue, /maxlength="300"/);
            assert.doesNotMatch(cue, /\brequired\b/);
        }
    } finally {
        await server.close();
    }
});
