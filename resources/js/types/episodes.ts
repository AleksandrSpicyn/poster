import type { ChannelType } from '@/types';
import type { ProjectSummary } from '@/types/projects';
import type { SeriesSummary } from '@/types/series';

export interface EpisodeMedia {
    id: number;
    collection: string;
    mime_type: string;
    url: string;
}
interface GenerationOperation {
    stage_label: string;
    loopling_video?: boolean;
    budget_approval?: boolean;
    approval_used?: boolean;
    approved_frame_media_id?: number | null;
    can_retry_download: boolean;
    retrying_download: boolean;
    id: number;
    stage: string;
    status: string;
    status_label: string;
    rejected_inputs?: string[];
    error_code: string | null;
    cancel_requested_at: string | null;
}
export interface ShotTake {
    inputs?: {
        video_images: number[];
        images: number[];
        speakers: { name: string; sample: number | null }[];
        prompt: string;
        duration: number;
        model: string;
    };
    id: number;
    shot_id: number;
    take_number: number;
    generated: boolean;
    media: EpisodeMedia[];
    operations: GenerationOperation[];
}
export interface ShotSummary {
    title?: string | null;
    plan_type?: string | null;
    transition_mode_label: string;
    id: number;
    scene_id: number;
    position: number;
    duration_ms: number;
    action: string;
    camera?: {
        description?: string;
        direction?: { cues?: ShotCue[]; video_model?: string | null; video_resolution?: string | null; last_frame_asset_id?: number | null };
    };
    dialogue?: { text: string; delivery?: string | null }[] | null;
    transition_mode: string;
    source_prompt_id: number | null;
    source_assembly_id: number | null;
    takes: ShotTake[];
}
interface SceneSummary {
    id: number;
    position: number;
    title: string;
    is_closed: boolean;
    shots: ShotSummary[];
}
export interface EpisodeRevisionSummary {
    created_at: string | null;
    id: number;
    number: number;
    title: string;
    objective: string;
    status: string;
    source_assembly_id: number | null;
    base_continuity_version: number;
    context: {
        video_model?: string | null;
        video_resolution?: string | null;
        specification_version: number | null;
        confirmed_events: string | null;
        character_state: string | null;
        open_threads: string | null;
        scene_closed: boolean | null;
    };
    scenes: SceneSummary[];
}
export interface EpisodeAssemblySummary {
    requires_audio_review?: boolean;
    id: number;
    episode_revision_id: number;
    number: number;
    status: string;
    lock_version: number;
    duration_ms: number | null;
    selection?: { shot_id?: number; prompt_id?: number; trim_start_ms?: number; trim_end_ms?: number; dialogue_offset_ms?: number }[];
    error_message: string | null;
    continuity_snapshot: { confirmed_events?: string; character_state?: string; open_threads?: string; scene_closed?: boolean };
    media: EpisodeMedia[];
    created_at?: string | null;
    accepted_at: string | null;
}
export interface PublicationSummary {
    title?: string | null;
    platform?: ChannelType | null;
    url?: string | null;
    id: number;
    episode_assembly_id: number;
    channel_id: number;
    can_verify: boolean;
    channel_name: string | null;
    status: string;
    error_message: string | null;
    created_at: string | null;
    scheduled_at: string | null;
    published_at: string | null;
}
interface EpisodeSummary {
    id: number;
    series_id: number;
    number: number;
    title: string;
    objective?: string | null;
    lock_version: number;
    validity: string;
    current_revision_id: number | null;
    accepted_assembly_id: number | null;
    revisions?: { number: number; title: string; status: string }[];
    current_revision: EpisodeRevisionSummary | null;
    accepted_assembly: EpisodeAssemblySummary | null;
    script_generation_status: string | null;
    script_generation_error: string | null;
}
interface ShotCue {
    kind: 'sound' | 'text' | 'insert';
    text: string;
    start_ms: number;
    end_ms: number;
    asset_id?: number | null;
}

export interface EpisodeWorkspaceProps {
    project: Pick<ProjectSummary, 'id'>;
    series: Pick<SeriesSummary, 'id' | 'name'>;
    episode: EpisodeSummary;
    assemblies: EpisodeAssemblySummary[];
    publications: PublicationSummary[];
    navigation?: { previous: EpisodeNeighbour | null; next: EpisodeNeighbour | null; position: number; total: number };
}
interface EpisodeNeighbour {
    id: number;
    title: string;
}
