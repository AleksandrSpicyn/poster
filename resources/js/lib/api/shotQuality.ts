import { csrfHeaders } from './csrf';
import { readJsonObject } from './json';

export async function shotRequest<T>(url: string, body?: object, signal?: AbortSignal): Promise<T> {
    const response = await fetch(url, {
        method: body === undefined ? 'GET' : 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', ...(body === undefined ? {} : { ...csrfHeaders(), 'Content-Type': 'application/json' }) },
        body: body === undefined ? undefined : JSON.stringify(body),
        signal,
    });
    const data = await readJsonObject(response);
    if (!response.ok || !data) {
        const messages = data?.errors && typeof data.errors === 'object' ? Object.values(data.errors).flat().join(' ') : '';
        throw new Error(messages || (typeof data?.message === 'string' ? data.message : 'Не удалось загрузить данные плана.'));
    }
    return data as T;
}
export const usd = (cents: number) => (cents / 100).toLocaleString('ru-RU', { style: 'currency', currency: 'USD' });
interface Fact {
    subject: string;
    value: string;
    aspect: string;
}
export interface TakeInspection {
    duration_ms: number;
    findings: { kind: string; frame_ms: number | null; evidence: string; confidence: number }[];
    action_order?: {
        prerequisite: string;
        response: string;
        status: 'observed_in_order' | 'response_before_prerequisite' | 'insufficient_evidence';
        observations: { frame_ms: number; evidence: string }[];
    } | null;
    speech_evidence?: { transcript_available: boolean; gaps_rechecked: boolean } | null;
    shot_transitions?: {
        continuous_take: boolean | null;
        checked: boolean;
        candidates: { previous_frame_ms: number; frame_ms: number; score: number; possible_flash: boolean }[] | null;
    };
    dialogue_repetitions?: { after_line: number; word: string; start_ms: number; end_ms: number; probability: number }[];
    dialogue_timing?: {
        line: number;
        planned_start_ms: number;
        planned_end_ms: number;
        observed_start_ms: number | null;
        observed_end_ms: number | null;
        status: 'outside_window' | 'within_tolerance' | 'transcript_unavailable' | 'inconclusive';
    }[];
    dialogue_acoustics?: {
        line: number;
        planned_end_ms: number;
        candidate_end_ms: number | null;
        status: 'candidate' | 'inconclusive' | 'audio_unavailable';
    }[];
}
export interface TakeAssessment {
    version: number;
    human_version: number | null;
    decision: string | null;
    observations: {
        defects: { kind: string; start_ms: number; end_ms: number; evidence: string }[];
        usable_intervals: { start_ms: number; end_ms: number }[];
    } | null;
}
export interface ShotWorkspace {
    state: { before: Fact[]; after: Fact[] };
    payload: Record<string, unknown> | null;
    reference_ids: number[];
    unverified_rights_ids: number[];
    source_location_warning?: string | null;
    missing_dialogue_delivery_lines?: number[];
    estimate: { estimated_cents: number } | null;
    errors: Record<string, string[]>;
    reviews: Record<number, TakeAssessment>;
    lab: {
        source_shot_id: number;
        plan_type: string | null;
        dialogue_lines: number;
        revision_number: number;
        observed_ms: number;
        preparation_hash: string;
        preparation_known: boolean;
        opening_sha256: string | null;
        reference_count: number;
        animatic: boolean;
        model: string | null;
        resolution: string | null;
        repetitions: number;
        unconfirmed_attempts: number;
        reviewed: number;
        usable_ms: number;
        charges: { currency: string; amount_e8: number }[];
        takes_without_receipt: number;
        receipts_without_amount: number;
    }[];
}
