import { formatCount } from '@/lib/formatCount';
import type { EpisodeSummary, SeriesSummary, WorkState } from '@/types/series';

export interface StateLabel {
    state: WorkState;
    label: string;
}

export function clock(milliseconds: number) {
    const seconds = Math.max(0, Math.round(milliseconds / 1000));
    return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
}

type EpisodeFacts = Pick<EpisodeSummary, 'validity' | 'accepted_assembly_id' | 'current_revision_id' | 'script_generation_status'> &
    Partial<Pick<EpisodeSummary, 'has_video' | 'shots_count' | 'ready_shots_count'>>;

export function episodeState(episode: EpisodeFacts): StateLabel {
    if (episode.validity === 'requires_review') return { state: 'check', label: 'Нужна проверка' };
    if (episode.accepted_assembly_id) return { state: 'ready', label: 'Готова' };
    if (episode.script_generation_status === 'failed') return { state: 'failed', label: 'Ошибка сценария' };
    if (episode.script_generation_status === 'outcome_unknown') return { state: 'check', label: 'Сценарий требует сверки' };
    if (episode.has_video) return { state: 'work', label: 'Ролик собран' };
    if (episode.shots_count) {
        return {
            state: 'work',
            label: 'Готово ' + (episode.ready_shots_count ?? 0) + ' из ' + formatCount(episode.shots_count, 'кадра', 'кадров', 'кадров'),
        };
    }
    if (episode.current_revision_id || episode.script_generation_status) return { state: 'work', label: 'В работе' };
    return { state: 'plan', label: 'Запланирована' };
}

type SeriesFacts = Pick<SeriesSummary, 'archived_at' | 'episode_limit' | 'episodes_count' | 'accepted_episodes_count'>;

export function seriesState(series: SeriesFacts, states: WorkState[] = []): StateLabel {
    if (series.archived_at) return { state: 'plan', label: 'В архиве' };
    const total = series.episodes_count ?? states.length;
    if (!total) return { state: 'plan', label: 'Серий пока нет' };
    const complete = states.length === total;
    const ready = complete ? states.filter((state) => state === 'ready').length : series.accepted_episodes_count;
    if (ready === undefined) return { state: 'work', label: formatCount(total, 'серия', 'серии', 'серий') };
    const planned = Math.max(total, series.episode_limit ?? 0);
    if (ready >= planned) return { state: 'ready', label: 'Все серии готовы: ' + ready };
    return { state: 'work', label: 'Готово ' + ready + ' из ' + formatCount(planned, 'серии', 'серий', 'серий') };
}
