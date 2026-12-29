import assert from 'node:assert/strict';
import test from 'node:test';
import { scheduledDays } from '../../resources/js/lib/scheduledPosts.ts';

const now = new Date('2026-12-31T20:30:00Z');
const post = {
    project_id: 1,
    prompt_id: null,
    episode_assembly_id: 42,
    series_assembly_id: null,
    part_number: 1,
    scheduled_at: '2026-12-31T20:59:00Z',
    title: 'Одинаковое название',
};

test('Расписание объединяет каналы одного выпуска, разделяет проекты, источники, части и время', () => {
    const versions = [
        {},
        { channel_id: 2 },
        { project_id: 2 },
        { part_number: 2 },
        { episode_assembly_id: null, series_assembly_id: 42 },
        { episode_assembly_id: null, prompt_id: 42 },
        { episode_assembly_id: null },
        { episode_assembly_id: null },
        { scheduled_at: '2026-12-31T20:59:01Z' },
    ];
    const [day] = scheduledDays(
        versions.map((changes, id) => ({ ...post, id, channel_id: 1, ...changes })),
        now,
    );
    assert.deepEqual(
        day.releases.map((release) => release.posts.map(({ id }) => id)),
        [[0, 1], [2], [3], [4], [5], [6], [7], [8]],
    );
});

test('Дата и время меняются в полночь по Москве, включая смену года', () => {
    assert.deepEqual(scheduledDays([], now), []);
    const days = scheduledDays([post, { ...post, scheduled_at: '2026-12-31T21:00:00Z' }], now);
    assert.deepEqual(
        days.map((day) => [day.name, day.releases[0].time]),
        [
            ['сегодня', '23:59'],
            ['завтра', '00:00'],
        ],
    );
});
