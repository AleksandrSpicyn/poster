import assert from 'node:assert/strict';
import test from 'node:test';
import { measuredPoints, observationLabel, publicationDays, rangeLabel, rankedPublications } from '../../resources/js/lib/analytics.ts';

test('Отчёт различает нулевое наблюдение, пропуск и прирост за несколько дней', () => {
    const dates = ['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04'];
    const days = publicationDays(dates, {
        snapshots: { [dates[0]]: 0, [dates[2]]: 5, [dates[3]]: 5 },
        intervals: [
            { from: dates[0], to: dates[2], change: 5 },
            { from: dates[2], to: dates[3], change: 0 },
        ],
    });
    assert.deepEqual(days.map(observationLabel), [
        '0 · первое наблюдение',
        'Нет наблюдения',
        '5 · прирост за ' + rangeLabel(dates[0], dates[2]) + ' +5',
        '5 · прирост 0',
    ]);
});

test('Линия соединяет замеры через пропуск с исходными координатами и сохраняет ноль', () => {
    const points = [
        { x: 0, value: null },
        { x: 20, value: 0 },
        { x: 40, value: null },
        { x: 60, value: null },
        { x: 80, value: 12 },
        { x: 100, value: null },
    ];
    assert.deepEqual(measuredPoints(points), [points[1], points[4]]);
    assert.deepEqual(measuredPoints([points[0]]), []);
    assert.deepEqual(measuredPoints(points.slice(0, 2)), [points[1]]);
    assert.equal(points.length, 6);
});

test('Рейтинг меняет порядок по показателю и отличает ноль от отсутствующего значения', () => {
    const first = { latest: { views: 20, likes: 0 } };
    const second = { latest: { views: 10, likes: 2 } };
    const partial = { latest: { likes: 1 } };
    const items = [first, second, partial];
    assert.deepEqual(rankedPublications(items, 'views'), [first, second]);
    assert.deepEqual(rankedPublications(items, 'likes'), [second, partial, first]);
    assert.deepEqual(rankedPublications(items, 'shares'), []);
});
