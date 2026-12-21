<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogTitle, DialogDescription, DialogFooter, DialogTrigger } from '@/components/ui/dialog';
import { useFormApi } from '@/lib/api/useFormApi';
import { activeTake, keepShotLocation } from '@/lib/shotTakes';
import type { ShotSummary, EpisodeRouteParams, ContinuationSource, EpisodeWorkspaceProps } from '@/types/episodes';
import type { SeriesSummary } from '@/types/series';
const props = defineProps<{
    shot: ShotSummary;
    heading: string;
    params: EpisodeRouteParams & { revision: number; scene: number; shot: number };
    sourceOptions: ContinuationSource[];
    requestKey: string;
    archived: boolean;
    approved: boolean;
    projectEnabled: boolean;
    secondary: boolean;
}>();
const page = usePage<{
    episode: EpisodeWorkspaceProps['episode'];
    series: SeriesSummary;
    looplingLimits: Record<string, { default_resolution: string; max_reference_video_seconds: number }>;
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
const open = ref(false);
const form = useForm({
    animatic_id: null as number | null,
    source_prompt_id: null as number | null,
    new_take: false,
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
    if (!rates) return '';
    const seconds = props.shot.duration_ms / 1000;
    const price = (billable: number, rate: number) =>
        (Math.ceil((billable * rate) / 100) / 100).toLocaleString('ru-RU', { style: 'currency', currency: 'USD' });
    if (!form.animatic_id) return price(seconds, rates[0]);
    const duration = selectedAnimatic.value?.duration_ms;
    const floor = model.value === 'happywan' ? 2 : Math.ceil((seconds * 2) / 3);
    if (!duration) return price(seconds + floor, rates[1]) + ' – ' + price(seconds + maxAnimaticSeconds.value, rates[1]);
    return price(seconds + Math.max(floor, Math.ceil(duration / 1000)), rates[1]);
});
const reason = computed(() => {
    if (props.archived) return 'Сериал в архиве.';
    if (!props.projectEnabled) return 'Проект выключен.';
    if (!props.approved) return 'Для генерации утвердите сценарий.';
    if (props.shot.takes.some((t) => t.operations.some((op) => op.status === 'submission_unknown')))
        return 'Сначала проверьте результат у провайдера.';
    if (props.shot.takes.some(activeTake)) return 'Сначала завершите текущую попытку.';
    return '';
});
const label = computed(() => (props.shot.takes.length ? 'Создать новый дубль' : 'Создать кадр'));
function toggle(value: boolean) {
    if (form.processing) return;
    if (value) {
        form.animatic_id = null;
        form.source_prompt_id = props.shot.transition_mode === 'new_scene' ? null : props.shot.source_prompt_id;
        form.clearErrors();
    }
    open.value = value;
}
function generate() {
    if (reason.value || form.processing) return;
    form.new_take = props.shot.takes.length > 0;
    submit(form, ['shots.generate', { ...props.params }], {
        preserveScroll: true,
        preserveState: 'errors',
        onBeforeUpdate: keepShotLocation(props.shot.id),
        onSuccess: () => {
            open.value = false;
        },
    });
}
</script>
<template>
    <div class="grid justify-items-start gap-1">
        <Dialog :open="open" @update:open="toggle"
            ><DialogTrigger as-child
                ><Button :variant="secondary || reason ? 'outline' : 'default'" :disabled="!!reason || form.processing">{{
                    label
                }}</Button></DialogTrigger
            >
            <DialogContent
                ><DialogTitle>{{ label }}</DialogTitle
                ><DialogDescription class="wrap-anywhere">{{ heading }}</DialogDescription>
                <form class="grid gap-4" @submit.prevent="generate">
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
                    <label v-if="maxAnimaticSeconds > 0" class="grid gap-2 text-sm">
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
                        <span v-if="!animatics.length" class="text-muted-foreground text-xs"
                            >Для подсказки движения загрузите MP4 как готовую вставку в материалы сериала.</span
                        >
                    </label>
                    <p v-if="model === 'magi-2'" class="text-muted-foreground text-sm">
                        MAGI-2 использует кадр как визуальный ориентир. Начало ролика может отличаться. Для аниматика выберите модель с поддержкой
                        видеореференса.
                    </p>
                    <p v-if="estimate" class="text-muted-foreground text-sm">
                        {{ shot.duration_ms / 1000 }} с · {{ resolution
                        }}<template v-if="selectedAnimatic?.duration_ms"> · Аниматик {{ selectedAnimatic.duration_ms / 1000 }} с</template
                        ><br />Оценка стоимости дубля — {{ estimate }}
                    </p>
                    <p v-else class="text-muted-foreground text-sm">Провайдер может списать средства за генерацию.</p>
                    <InputError :message="Object.values(form.errors).join(' ') || reason" />
                    <DialogFooter class="sm:grid sm:grid-cols-2">
                        <DialogClose as-child>
                            <Button type="button" variant="outline" class="w-full" :disabled="form.processing">Отмена</Button>
                        </DialogClose>
                        <Button type="submit" class="w-full" :disabled="!!reason || form.processing">Запустить генерацию</Button>
                    </DialogFooter>
                </form>
            </DialogContent></Dialog
        >
        <p v-if="reason" class="text-muted-foreground text-xs">{{ reason }}</p>
    </div>
</template>
