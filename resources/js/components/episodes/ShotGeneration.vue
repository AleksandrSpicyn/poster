<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { usd } from '@/lib/api/shotQuality';
import { useFormApi } from '@/lib/api/useFormApi';
import { activeTake, keepShotLocation } from '@/lib/shotTakes';
import type { ShotSummary, EpisodeRouteParams, ContinuationSource, EpisodeWorkspaceProps } from '@/types/episodes';
import type { SeriesSummary } from '@/types/series';
const props = defineProps<{
    shot: ShotSummary;
    params: EpisodeRouteParams & { revision: number; scene: number; shot: number };
    sourceOptions: ContinuationSource[];
    requestKey: string;
    approved: boolean;
    projectEnabled: boolean;
}>();
const page = usePage<{
    episode: EpisodeWorkspaceProps['episode'];
    series: SeriesSummary;
    looplingLimits: Record<string, { label: string; default_resolution: string; max_reference_video_seconds: number }>;
    defaultLooplingModel?: string | null;
    looplingRates: Record<string, Record<string, number[]>>;
}>();
const pinned = computed(() =>
    page.props.episode.current_revision?.id === props.params.revision ? page.props.episode.current_revision.context : undefined,
);
const model = computed(
    () =>
        props.shot.camera?.direction?.video_model ??
        pinned.value?.video_model ??
        page.props.series.specification.video_model ??
        page.props.defaultLooplingModel ??
        '',
);
const animatics = computed(() => (page.props.series.assets ?? []).filter((asset) => asset.kind === 'insert' && asset.extension === 'mp4'));
const submit = useFormApi();

const form = useForm({
    animatic_id: null as number | null,
    source_prompt_id: props.shot.transition_mode === 'new_scene' ? null : props.shot.source_prompt_id,
    max_usd_cents: null as number | null,
    new_take: false,
    launch_video: true,
    request_key: props.requestKey + '-' + props.shot.id,
});
const selectedAnimatic = computed(() => animatics.value.find((asset) => asset.id === form.animatic_id));
const limits = computed(() => page.props.looplingLimits[model.value]);
const maxAnimaticSeconds = computed(() => (props.shot.camera?.direction?.last_frame_asset_id ? 0 : (limits.value?.max_reference_video_seconds ?? 0)));
const resolution = computed(
    () =>
        props.shot.camera?.direction?.video_resolution ??
        pinned.value?.video_resolution ??
        page.props.series.specification.video_resolution ??
        limits.value?.default_resolution ??
        '',
);
const estimate = computed(() => {
    const rates = page.props.looplingRates?.[model.value]?.[resolution.value];
    if (!rates) return null;
    const seconds = props.shot.duration_ms / 1000;
    if (!form.animatic_id) return Math.ceil((seconds * rates[0]) / 100);
    const duration = selectedAnimatic.value?.duration_ms;
    const floor = model.value === 'happywan' ? 2 : Math.ceil((seconds * 2) / 3);
    const input = duration ? Math.max(floor, Math.ceil(duration / 1000)) : maxAnimaticSeconds.value;
    return Math.ceil(((seconds + input) * rates[1]) / 100);
});
const reason = computed(() => {
    if (!props.projectEnabled) return 'Проект выключен.';
    if (!props.approved) return 'Для генерации утвердите сценарий.';
    if (props.shot.takes.length >= 10) return 'Для следующего дубля нужна новая редакция сценария.';
    if (limits.value && !estimate.value) return 'Стоимость недоступна. Проверьте настройки модели.';
    return '';
});
function generate() {
    if (reason.value || form.processing) return;
    form.max_usd_cents = estimate.value;
    form.new_take = props.shot.takes.length > 0;
    submit(form, ['shots.generate', { ...props.params }], {
        preserveScroll: true,
        preserveState: 'errors',
        onBeforeUpdate: keepShotLocation(props.shot.id),
    });
}
</script>
<template>
    <div v-if="!shot.takes.some(activeTake)" class="grid min-w-0 gap-3">
        <p v-if="reason" class="text-muted-foreground text-sm">{{ reason }}</p>
        <template v-else>
            <div class="take-launch">
                <div>
                    <strong>{{ limits?.label || model || 'Видео' }}</strong>
                    <p class="text-muted-foreground text-sm">
                        {{ shot.duration_ms / 1000 }} с · {{ resolution }}
                        <template v-if="estimate"> · до {{ usd(estimate) }}</template>
                        <template v-else> · стоимость по тарифу провайдера</template>
                    </p>
                </div>
                <Button type="button" :disabled="form.processing" @click="generate">
                    {{ form.processing ? 'Запускаем…' : shot.takes.length ? 'Запустить новый дубль' : 'Запустить генерацию' }}
                </Button>
            </div>
            <InputError :message="Object.values(form.errors).join(' ')" />
            <details v-if="shot.transition_mode !== 'new_scene' || (maxAnimaticSeconds > 0 && animatics.length)" class="border-t">
                <summary>Настройки генерации</summary>
                <div class="grid min-w-0 gap-3">
                    <label v-if="shot.transition_mode !== 'new_scene'" class="grid gap-2 text-sm"
                        >Откуда начать
                        <select
                            v-model="form.source_prompt_id"
                            class="bg-background border-input h-12 w-full min-w-0 rounded-lg border px-3"
                            :disabled="form.processing"
                        >
                            <option :value="null">Источник из сценария</option>
                            <option
                                v-if="form.source_prompt_id && !sourceOptions.some((source) => source.id === form.source_prompt_id)"
                                :value="form.source_prompt_id"
                                disabled
                            >
                                Сохранённый источник №{{ form.source_prompt_id }}
                            </option>
                            <option v-for="source in sourceOptions" :key="source.id" :value="source.id">{{ source.label }}</option>
                        </select>
                    </label>
                    <label v-if="maxAnimaticSeconds > 0 && animatics.length" class="grid gap-2 text-sm">
                        Аниматик Blender
                        <select v-model="form.animatic_id" class="list-select" :disabled="form.processing">
                            <option :value="null">Без аниматика</option>
                            <option
                                v-for="asset in animatics"
                                :key="asset.id"
                                :value="asset.id"
                                :disabled="asset.duration_ms != null && (asset.duration_ms < 2000 || asset.duration_ms > maxAnimaticSeconds * 1000)"
                            >
                                {{ asset.label }}
                            </option>
                        </select>
                        <span class="text-muted-foreground text-xs">MP4 от 2 до {{ maxAnimaticSeconds }} с</span>
                    </label>
                </div>
            </details>
            <p v-if="model === 'magi-2'" class="text-muted-foreground text-sm">
                MAGI-2 использует кадр как визуальный ориентир. Начало ролика может отличаться. Для аниматика выберите модель с поддержкой
                видеореференса.
            </p>
        </template>
    </div>
</template>
