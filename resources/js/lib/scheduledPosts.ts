import type { ScheduledPost } from '@/types/content';

interface ScheduledRelease {
    key: string;
    title: string;
    projectId: number;
    scheduledAt: string;
    time: string;
    posts: ScheduledPost[];
}

interface ScheduledDay {
    date: string;
    label: string;
    name: string;
    releases: ScheduledRelease[];
}

const timeZone = 'Europe/Moscow';
const isoDate = new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' });
const dayLabel = new Intl.DateTimeFormat('ru-RU', { timeZone, day: 'numeric', month: 'long' });
const weekday = new Intl.DateTimeFormat('ru-RU', { timeZone, weekday: 'long' });
const clock = new Intl.DateTimeFormat('ru-RU', { timeZone, hour: '2-digit', minute: '2-digit' });

function sourceKey(post: ScheduledPost) {
    if (post.prompt_id !== null) return 'prompt:' + post.prompt_id;
    if (post.episode_assembly_id !== null) return 'episode:' + post.episode_assembly_id;
    if (post.series_assembly_id !== null) return 'series:' + post.series_assembly_id;
    return 'request:' + post.id;
}

/** Каналы одного выпуска объединяются по источнику, проекту, части и точному времени. Название в ключ не входит. */
export function scheduledDays(posts: ScheduledPost[], now = new Date()): ScheduledDay[] {
    const today = isoDate.format(now);
    const tomorrow = isoDate.format(now.getTime() + 86_400_000);
    const days = new Map<string, ScheduledDay>();
    const releases = new Map<string, ScheduledRelease>();

    for (const post of posts) {
        const key = [sourceKey(post), post.project_id, post.part_number ?? '', post.scheduled_at].join('|');
        const existing = releases.get(key);
        if (existing) {
            existing.posts.push(post);
            continue;
        }

        const moment = new Date(post.scheduled_at);
        const date = isoDate.format(moment);
        const release: ScheduledRelease = {
            key,
            title: post.title || 'Публикация без названия',
            projectId: post.project_id,
            scheduledAt: post.scheduled_at,
            time: clock.format(moment),
            posts: [post],
        };
        const day = days.get(date) ?? {
            date,
            label: dayLabel.format(moment),
            name: date === today ? 'сегодня' : date === tomorrow ? 'завтра' : weekday.format(moment),
            releases: [],
        };
        day.releases.push(release);
        days.set(date, day);
        releases.set(key, release);
    }

    return [...days.values()];
}
