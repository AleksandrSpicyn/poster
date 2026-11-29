<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import InputError from '@/components/InputError.vue';
import type { SharedData } from '@/types';
import type { EpisodeWorkspaceProps, ScreenplayShot, ShotCue } from '@/types/episodes';

const shot = defineModel<ScreenplayShot>({ required: true });
const props = defineProps<{ disabled: boolean; error: (field: string) => string | undefined }>();
const page = usePage<SharedData & EpisodeWorkspaceProps>();
const labels = { dialogue: 'Реплика', sound: 'Звук', text: 'Титр', insert: 'Вставка' };
type Kind = keyof typeof labels;
const rows = computed(() => [
    ...shot.value.dialogue.map((line, index) => ({ ...line, kind: 'dialogue' as const, index })),
    ...(shot.value.direction?.cues ?? []).map((cue, index) => ({ ...cue, index })),
]);
const open = ref(false);
const kind = ref<Kind>('dialogue');
const index = ref(-1);
const text = ref('');
const start = ref<number | ''>('');
const end = ref<number | ''>('');
const assetId = ref<number | null>(null);
let trigger: HTMLElement | null = null;
watch(shot, () => {
    open.value = false;
});
function edit(type: Kind, i: number, event: Event) {
    trigger = event.currentTarget as HTMLElement;
    kind.value = type;
    index.value = i;
    const item = type === 'dialogue' ? shot.value.dialogue[i] : shot.value.direction?.cues[i];
    text.value = item?.text ?? '';
    start.value = item ? (item.start_ms ?? '') : 0;
    end.value = item ? (item.end_ms ?? '') : shot.value.duration_ms;
    assetId.value = item && 'asset_id' in item ? (item.asset_id ?? null) : null;
    open.value = true;
}
const fieldError = (field: string) =>
    index.value < 0 ? undefined : props.error((kind.value === 'dialogue' ? 'dialogue.' : 'direction.cues.') + index.value + '.' + field);
const untimed = computed(() => kind.value === 'dialogue' && start.value === '' && end.value === '');
const startError = computed(() =>
    !untimed.value && (start.value === '' || !Number.isInteger(start.value) || start.value < 0 || start.value >= shot.value.duration_ms)
        ? 'Укажите начало внутри кадра в миллисекундах.'
        : '',
);
const endError = computed(() =>
    !untimed.value && (end.value === '' || !Number.isInteger(end.value) || end.value <= Number(start.value) || end.value > shot.value.duration_ms)
        ? 'Конец должен быть позже начала и в пределах кадра.'
        : '',
);
const assets = computed(
    () => page.props.series.assets?.filter((a) => a.kind === kind.value && a.format === (kind.value === 'sound' ? 'audio' : 'image')) ?? [],
);
function save() {
    if (props.disabled || startError.value || endError.value || !text.value.trim() || (kind.value === 'insert' && !assetId.value)) return;
    if (kind.value === 'dialogue') {
        Object.assign(shot.value.dialogue[index.value], {
            text: text.value,
            start_ms: untimed.value ? null : Number(start.value),
            end_ms: untimed.value ? null : Number(end.value),
        });
    } else {
        shot.value.direction ??= { visible_character_ids: null, reference_ids: [], review_frame: false, cues: [] };
        const cue: ShotCue = {
            kind: kind.value,
            text: text.value,
            start_ms: Number(start.value),
            end_ms: Number(end.value),
            asset_id: assetId.value,
        };
        if (index.value < 0) shot.value.direction.cues.push(cue);
        else shot.value.direction.cues[index.value] = cue;
    }
    open.value = false;
}
function remove() {
    if (!props.disabled && index.value >= 0 && kind.value !== 'dialogue') shot.value.direction?.cues.splice(index.value, 1);
    open.value = false;
}
const percent = (ms: number) => Math.max(0, Math.min(100, (100 * ms) / Math.max(1, shot.value.duration_ms)));
const intervalLabel = (start?: number | null, end?: number | null) =>
    start == null || end == null ? 'Время не задано' : start / 1000 + ' – ' + end / 1000 + ' с';
const section = ref<HTMLElement | null>(null);
function restoreFocus(event: Event) {
    event.preventDefault();
    (trigger?.isConnected ? trigger : section.value)?.focus();
}
</script>
<template>
    <section ref="section" tabindex="-1" class="grid min-w-0 gap-3">
        <div class="flex justify-between gap-2">
            <h3 class="font-semibold">События кадра</h3>
            <span>0 – {{ shot.duration_ms / 1000 }} с</span>
        </div>
        <div class="grid grid-cols-[minmax(4.25rem,auto)_minmax(0,1fr)] items-center gap-x-3 gap-y-2">
            <div aria-hidden="true"></div>
            <div class="text-muted-foreground flex justify-between text-xs">
                <span v-for="tick in [0, 1, 2, 3, 4]" :key="tick">{{ (shot.duration_ms * tick) / 4000 }} с</span>
            </div>
            <template v-for="row in rows" :key="row.kind + '-' + row.index">
                <div class="grid gap-1">
                    <strong class="text-sm">{{ labels[row.kind] }}</strong><small class="text-muted-foreground">{{
                        intervalLabel(row.start_ms, row.end_ms)
                    }}</small>
                </div>
                <button
                    type="button"
                    class="event-track relative isolate min-h-11 min-w-0 rounded-md border text-left"
                    :aria-label="labels[row.kind] + ' · ' + row.text + ' · ' + intervalLabel(row.start_ms, row.end_ms)"
                    @click="edit(row.kind, row.index, $event)"
                >
                    <span
                        v-if="row.start_ms != null && row.end_ms != null"
                        class="border-primary/50 bg-primary/20 absolute inset-y-1 -z-10 rounded border"
                        :style="{ left: percent(row.start_ms) + '%', right: 100 - percent(row.end_ms) + '%' }"
                    ></span>
                    <span class="block truncate px-2 text-sm">{{ row.text || labels[row.kind] }}</span>
                </button>
                <InputError
                    v-if="row.end_ms != null && row.end_ms > shot.duration_ms"
                    class="col-span-2"
                    message="Интервал выходит за длительность кадра. Измените конец события."
                />
            </template>
        </div>
        <p v-if="!rows.length" class="text-muted-foreground text-sm">В кадре пока нет событий.</p>
        <div class="flex flex-wrap gap-2">
            <Button
                v-for="type in ['sound', 'text', 'insert'] as const"
                :key="type"
                type="button"
                variant="outline"
                :disabled="disabled || (shot.direction?.cues.length ?? 0) >= 20"
                @click="edit(type, -1, $event)"
                >Добавить {{ { sound: 'звук', text: 'титр', insert: 'вставку' }[type] }}</Button
            >
        </div>
        <Dialog v-model:open="open"
            ><DialogContent class="max-h-[85dvh] overflow-auto" :aria-describedby="undefined" @close-auto-focus="restoreFocus"
                ><DialogTitle>{{ labels[kind] }}</DialogTitle>
                <form class="grid min-w-0 gap-4" @submit.prevent="save">
                    <fieldset :disabled="disabled" class="grid min-w-0 gap-4">
                        <label class="grid gap-2"
                            >{{ kind === 'sound' ? 'Описание звука' : 'Текст'
                            }}<textarea
                                v-model="text"
                                required
                                :maxlength="kind === 'dialogue' ? 2000 : 500"
                                class="rounded-md border p-3"
                            /><InputError :message="fieldError('text')" />
                        </label>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="grid gap-2"
                                >Начало, мс<input v-model.number="start" type="number" step="1" class="h-12 rounded-md border px-3" /><InputError
                                    :message="startError || fieldError('start_ms')"
                            /></label>
                            <label class="grid gap-2"
                                >Конец, мс<input v-model.number="end" type="number" step="1" class="h-12 rounded-md border px-3" /><InputError
                                    :message="endError || fieldError('end_ms')"
                            /></label>
                        </div>
                        <label v-if="kind === 'sound' || kind === 'insert'" class="grid gap-2"
                            >Материал<select v-model="assetId" class="list-select w-full" :required="kind === 'insert'">
                                <option :value="null">{{ kind === 'sound' ? 'Сгенерировать по описанию' : 'Выберите изображение' }}</option>
                                <option v-for="a in assets" :key="a.id" :value="a.id">{{ a.label }}</option></select
                            ><InputError :message="fieldError('asset_id')"
                        /></label>
                    </fieldset>
                    <div class="flex flex-wrap gap-2">
                        <Button v-if="kind !== 'dialogue' && index >= 0" type="button" variant="outline" :disabled="disabled" @click="remove"
                            >Удалить событие</Button
                        ><DialogClose as-child><Button type="button" variant="outline">Отмена</Button></DialogClose
                        ><Button type="submit" :disabled="disabled || !!startError || !!endError">Сохранить</Button>
                    </div>
                </form>
            </DialogContent></Dialog
        >
    </section>
</template>

<style scoped>
.event-track {
    background-color: var(--muted);
    background-image: linear-gradient(to right, var(--border) 1px, transparent 1px);
    background-size: 25% 100%;
}
</style>
