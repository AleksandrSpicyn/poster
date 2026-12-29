import type { ProductionRun } from '@/types/production';
import type { ProjectSummary } from '@/types/projects';

export interface SeriesSpecification {
    premise: string;
    visual_style: string;
    language: string;
    audience: string;
    episode_duration_seconds: number;
    video_model?: string | null;
    video_resolution?: string | null;
    shot_duration_seconds?: number;
    narrative_rules: string;
    audio_mode: string;
    story_outline?: string;
    cycle_structure?: string;
    scene_mode?: string;
}

export interface SeriesCast {
    lead_character_id: number | null;
    voice_description: string | null;
    use_series_voice: boolean;
}

/** Состояние серии, кадра или публикации в разделе «Сериалы». */
export type WorkState = 'ready' | 'work' | 'failed' | 'check' | 'plan';

export const assetKinds = {
    wardrobe: 'Гардероб',
    location: 'Место',
    ensemble: 'Ансамбль',
    prop: 'Реквизит',
    insert: 'Готовая вставка',
    sound: 'Звук',
    season: 'Сценарий сезона',
} as const;
export interface SeriesAsset {
    id: number;
    label: string;
    kind: keyof typeof assetKinds;
    format: 'image' | 'audio' | 'video' | 'json' | null;
    extension: string;
    duration_ms?: number | null;
    size: number;
    url: string;
    created_at?: string | null;
    character_id?: number | null;
}

export interface SeriesSummary {
    assets?: SeriesAsset[];
    last_episode_number?: number | null;
    cast_settings?: SeriesCast | null;
    id: number;
    project_id: number;
    name: string;
    specification: SeriesSpecification;
    specification_version: number;
    continuity_version: number;
    lock_version: number;
    automation_enabled: boolean;
    auto_publish: boolean;
    output_mode: string;
    cycle_plan?: { objective: string; parts: { number: number; objective: string; expected_result: string }[] } | null;
    cycle_paused?: boolean;
    episode_limit: number | null;
    latest_production?: (ProductionRun & { automatic_delivery: boolean }) | null;
    archived_at: string | null;
    characters_count?: number;
    episodes_count?: number;
    accepted_episodes_count?: number;
    /** По возрастанию номера серии. */
    episode_states?: WorkState[];
    project?: Pick<ProjectSummary, 'id' | 'name' | 'prompt' | 'cover'>;
}

interface CharacterReference {
    file_name: string | null;
    id: number;
    label: string;
    view: string;
    checksum: string | null;
    url: string;
}

export interface CharacterRevision {
    title?: string | null;
    id: number;
    character_id: number;
    number: number;
    status: string;
    description: string;
    appearance: Record<string, unknown>;
    voice: Record<string, unknown>;
    lock_version: number;
    approved_at: string | null;
    references?: CharacterReference[];
    voice_sample?: CharacterReference | null;
}

export interface CharacterSummary {
    story_role?: string | null;
    id: number;
    series_id: number;
    name: string;
    current_revision_id: number | null;
    lock_version: number;
    archived_at: string | null;
    current_revision?: CharacterRevision | null;
}

export interface EpisodeSummary {
    delivery_channel_ids?: number[] | null;
    objective?: string | null;
    current_revision_id: number | null;
    accepted_assembly_id: number | null;
    script_generation_status: string | null;
    id: number;
    series_id: number;
    number: number;
    title: string;
    validity: string;
    cover?: { url: string; mime_type: string } | null;
    duration_ms?: number | null;
    has_video?: boolean;
    shots_count?: number;
    ready_shots_count?: number;
}

export interface CharacterRouteParams {
    project: number;
    series: number;
    character: number;
}

export interface AssemblyParameters {
    parts: { id: number | null; number: number; title: string | null; version: number | null; ready: boolean }[];
    can_build: boolean;
}
