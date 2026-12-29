import { publicationStates } from '@/lib/publicationStatus';
import type { StateLabel } from '@/lib/seriesStates';
import { activeTake, takeStatus } from '@/lib/shotTakes';
import type { EpisodeAssemblySummary, EpisodeMedia, EpisodeRevisionSummary, PublicationSummary, ShotSummary, ShotTake } from '@/types/episodes';
import type { WorkState } from '@/types/series';

interface TakeView extends StateLabel {
    id: number;
    number: number;
    video?: EpisodeMedia;
    image?: EpisodeMedia;
}
export interface ShotView extends StateLabel {
    id: number;
    number: number;
    title: string | null;
    action: string;
    durationMs: number;
    /** Старые реплики могут не содержать авторской подачи. */
    lines: { text: string; delivery?: string | null }[];
    /** От нового дубля к старому. */
    takes: TakeView[];
    main?: TakeView;
    cover?: EpisodeMedia;
}
export interface VersionView {
    id: number;
    name: string;
    accepted: boolean;
    video: EpisodeMedia;
    durationMs: number | null;
    date: string | null;
    selection: NonNullable<EpisodeAssemblySummary['selection']>;
}

function takeState(take: ShotTake, inFinal: boolean): StateLabel {
    if (take.media.some((media) => media.collection === 'shot-video')) return { state: 'ready', label: inFinal ? 'В ролике' : 'Готов' };
    if (take.generated) return { state: 'failed', label: 'Видео недоступно' };
    const label = takeStatus(take);
    if (take.operations.some((operation) => operation.status === 'submission_unknown')) return { state: 'check', label };
    if (activeTake(take)) return { state: 'work', label };
    if (take.operations.some((operation) => operation.status === 'failed')) return { state: 'failed', label };
    return { state: 'plan', label };
}

function shotState(takes: TakeView[]): StateLabel {
    const latest = takes[0];
    if (!latest) return { state: 'plan', label: 'Пока нет дублей' };
    if (latest.state !== 'work' && latest.state !== 'check' && takes.some((take) => take.state === 'ready'))
        return { state: 'ready', label: 'Готов' };
    return { state: latest.state, label: latest.label };
}

function shotView(shot: ShotSummary, index: number, selected: Set<number>): ShotView {
    const takes = [...shot.takes]
        .sort((left, right) => right.take_number - left.take_number)
        .map((take) => ({
            id: take.id,
            number: take.take_number,
            video: take.media.find((media) => media.collection === 'shot-video'),
            image: take.media.find((media) => media.collection === 'shot-image'),
            ...takeState(take, selected.has(take.id)),
        }));
    const main = takes.find((take) => selected.has(take.id)) ?? takes.find((take) => take.state === 'ready') ?? takes[0];
    const illustrated = main?.image || main?.video ? main : takes.find((take) => take.image || take.video);
    return {
        id: shot.id,
        number: index + 1,
        title: shot.title || null,
        action: shot.action,
        durationMs: shot.duration_ms,
        lines: (shot.dialogue ?? []).filter((line) => line.text).map(({ text, delivery }) => ({ text, delivery })),
        takes,
        main,
        cover: illustrated?.image ?? illustrated?.video,
        ...shotState(takes),
    };
}

export function episodeShots(revision: EpisodeRevisionSummary | null, final?: VersionView): ShotView[] {
    const selected = new Set(final?.selection.flatMap((item) => (item.prompt_id ? [item.prompt_id] : [])));
    return (revision?.scenes ?? []).flatMap((scene) => scene.shots).map((shot, index) => shotView(shot, index, selected));
}

/** Собранные ролики от нового к старому. Номер сборки уникален только внутри редакции, поэтому нумерация сквозная. */
export function episodeVersions(assemblies: EpisodeAssemblySummary[], acceptedId: number | null): VersionView[] {
    return [...assemblies]
        .sort((left, right) => left.id - right.id)
        .flatMap((assembly) => {
            const video = assembly.media.find((media) => media.collection === 'episode-video');
            return video ? [{ assembly, video }] : [];
        })
        .map(({ assembly, video }, index) => ({
            id: assembly.id,
            name: assembly.id === acceptedId ? 'Итоговый ролик' : 'Версия ' + (index + 1),
            accepted: assembly.id === acceptedId,
            video,
            durationMs: assembly.duration_ms,
            date: assembly.created_at ?? assembly.accepted_at,
            selection: assembly.selection ?? [],
        }))
        .reverse();
}

export function shotAt(version: VersionView, milliseconds: number): number | null {
    let end = 0;
    for (const part of version.selection) {
        end += Math.max(0, (part.trim_end_ms ?? 0) - (part.trim_start_ms ?? 0));
        if (milliseconds < end) return part.shot_id ?? null;
    }
    return null;
}

const publicationTones: Record<string, WorkState> = { planned: 'plan', published: 'ready', submission_unknown: 'check', failed: 'failed' };

export function publicationState(publication: PublicationSummary): StateLabel & { note: string | null } {
    const notes: Record<string, string> = {
        inbox: 'Видео ждёт во входящих TikTok. Публикация завершается в приложении.',
        submission_unknown: 'Площадка не подтвердила получение. Ролик мог выйти.',
        failed: 'Площадка не сообщила подробности ошибки.',
    };
    return {
        state: publicationTones[publication.status] ?? 'work',
        label: publicationStates[publication.status] ?? publication.status,
        note: publication.status === 'published' ? null : publication.error_message || (notes[publication.status] ?? null),
    };
}

const moment = new Intl.DateTimeFormat('ru-RU', { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit', timeZone: 'UTC' });

export function publicationTime(publication: PublicationSummary) {
    const value = publication.published_at ?? publication.scheduled_at ?? publication.created_at;
    return value ? { value, label: moment.format(new Date(value)) } : null;
}

export type EpisodeLocation =
    | { kind: 'episode'; version?: number; section?: 'posts' }
    | { kind: 'shot'; id: number; take?: number }
    | { kind: 'review' }
    | { kind: 'post'; id: number };

/** Прежние ссылки #release, #shots/{id} и #shots/review продолжают работать. Остальные вкладки ведут на главную серии. */
export function parseEpisodeHash(hash: string): EpisodeLocation {
    const [key, id, detail, take] = hash.replace(/^#/, '').split('/');
    if (key === 'shots' && id === 'review') return { kind: 'review' };
    if (key === 'shots' && Number(id)) return { kind: 'shot', id: Number(id), take: detail === 'take' ? Number(take) || undefined : undefined };
    if (key === 'posts' && Number(id)) return { kind: 'post', id: Number(id) };
    if (key === 'posts' || key === 'release') return { kind: 'episode', section: 'posts' };
    if (key === 'version' && Number(id)) return { kind: 'episode', version: Number(id) };
    return { kind: 'episode' };
}
