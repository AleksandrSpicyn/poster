import vue from '@vitejs/plugin-vue';
import assert from 'node:assert/strict';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';

test('просмотр кадра показывает авторскую подачу отдельно от слов и открывает старую реплику без ремарки', async () => {
    const server = await createServer({
        configFile: false,
        plugins: [vue()],
        server: { middlewareMode: true, hmr: false },
        resolve: { alias: { '@': fileURLToPath(new URL('../../resources/js', import.meta.url)) } },
    });
    try {
        const { default: Details } = await server.ssrLoadModule('/resources/js/components/series/ShotDetails.vue');
        const { episodeShots } = await server.ssrLoadModule('/resources/js/lib/episodeView.ts');
        const dialogue = [{ text: 'Long shift.', delivery: 'Quiet on the last word.' }, { text: 'Another night.' }];
        const shots = episodeShots({ scenes: [{ shots: [{ id: 1, action: 'Закрывает дверь', dialogue, takes: [], duration_ms: 2000 }] }] });
        const html = await renderToString(createSSRApp(Details, { shot: shots[0], shots }));
        assert.match(html, />Long shift\.</);
        assert.match(html, />Подача: Quiet on the last word\.</);
        assert.match(html, />Another night\.</);
        assert.doesNotMatch(html, /<textarea|<form|undefined/);
    } finally {
        await server.close();
    }
});

test('просмотр выбирает дубль из принятой версии и открывает ссылки на кадры и публикации', async () => {
    const server = await createServer({
        configFile: false,
        plugins: [vue()],
        server: { middlewareMode: true, hmr: false },
        resolve: { alias: { '@': fileURLToPath(new URL('../../resources/js', import.meta.url)) } },
    });
    try {
        const { episodeShots, episodeVersions, parseEpisodeHash, publicationState } = await server.ssrLoadModule('/resources/js/lib/episodeView.ts');
        const media = [{ collection: 'episode-video', url: '/video' }];
        const selection = [{ shot_id: 3, prompt_id: 1 }];
        const versions = episodeVersions(
            [
                { id: 9, media },
                { id: 4, media, selection },
                { id: 11, media: [] },
            ],
            4,
        );
        assert.deepEqual(
            versions.map(({ id, accepted }) => [id, accepted]),
            [
                [9, false],
                [4, true],
            ],
        );
        const takes = [1, 2].map((id) => ({ id, take_number: id, media: [{ collection: 'shot-video' }], operations: [] }));
        const [shot] = episodeShots({ scenes: [{ shots: [{ id: 3, takes }] }] }, versions[1]);
        assert.equal(shot.main.id, 1);
        assert.equal(shot.takes.length, 2);
        assert.deepEqual(parseEpisodeHash('#shots/3/take/2'), { kind: 'shot', id: 3, take: 2 });
        assert.deepEqual(parseEpisodeHash('#shots/review'), { kind: 'review' });
        const { default: Posts } = await server.ssrLoadModule('/resources/js/components/series/EpisodePosts.vue');
        const html = await renderToString(createSSRApp(Posts, { publications: [], hasVideo: true }));
        for (const id of ['posts', 'release']) {
            assert.deepEqual(parseEpisodeHash('#' + id), { kind: 'episode', section: 'posts' });
            assert.ok(html.includes('id="' + id + '"'));
        }
        assert.deepEqual(parseEpisodeHash('#version/4'), { kind: 'episode', version: 4 });
        for (const hash of ['', '#overview', '#montage', '#screenplay']) assert.deepEqual(parseEpisodeHash(hash), { kind: 'episode' });
        assert.deepEqual(parseEpisodeHash('#posts/7'), { kind: 'post', id: 7 });
        assert.equal(publicationState({ status: 'submission_unknown' }).state, 'check');
    } finally {
        await server.close();
    }
});
