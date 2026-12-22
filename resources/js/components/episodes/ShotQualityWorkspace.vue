<script setup lang="ts">
import { computed, ref, watch, onMounted } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useRoute } from '@/composables/useRoute';
import { shotRequest, usd, type ShotWorkspace } from '@/lib/api/shotQuality';
import type { SharedData } from '@/types';
import type { EpisodeWorkspaceProps, ShotSummary, ShotTake } from '@/types/episodes';
import VideoApprovalDialog from './VideoApprovalDialog.vue';
import ShotRequestJson from './ShotRequestJson.vue';
import ShotTakeAssessment from './ShotTakeAssessment.vue';

const props = defineProps<{
    shot: ShotSummary;
    take?: ShotTake;
    params: { series: number; episode: number; revision: number; scene: number; shot: number };
    archived: boolean;
    heading: string;
}>();
const route = useRoute();
const page = usePage<SharedData & EpisodeWorkspaceProps>();
const baseVersion = page.props.episode.lock_version;
const tabs = { spec: 'Постановка', frames: 'Кадры и материалы', check: 'Проверка запроса', takes: 'Дубли', lab: 'Сравнение моделей' };
const tab = ref<keyof typeof tabs>('spec'),
    data = ref<ShotWorkspace>(),
    loading = ref(true),
    loadError = ref(''),
    reload = ref(0);
const action = ref(props.shot.action),
    camera = ref(props.shot.camera?.description ?? ''),
    saveError = ref(''),
    saving = ref(false),
    frameId = ref<number>();
const active = ref(false);
onMounted(() => {
    const section = window.location.hash.split('/')[2];
    if (section === 'review' || window.location.hash === '#shots/review') tab.value = 'takes';
    if (section === 'lab') tab.value = 'lab';
    active.value = true;
});
function selectLabShot(event: Event) {
    window.location.hash = 'shots/' + (event.target as HTMLSelectElement).value + '/lab';
}
watch(
    [active, reload, () => props.shot.takes.map((t) => [t.id, t.generated, t.operations.map((op) => op.status).join(',')].join('/')).join('-')],
    async ([mounted], _, cleanup) => {
        if (!mounted) return;
        const controller = new AbortController();
        cleanup(() => controller.abort());
        loading.value = true;
        loadError.value = '';
        try {
            const loaded = await shotRequest<ShotWorkspace>(route('shots.quality-workspace', props.params), undefined, controller.signal);
            if (!controller.signal.aborted) data.value = loaded;
        } catch (e) {
            if (!controller.signal.aborted) loadError.value = (e as Error).message;
        } finally {
            if (!controller.signal.aborted) loading.value = false;
        }
    },
    { immediate: true },
);
const images = computed(() => {
    const refs = new Set(data.value?.reference_ids ?? []);
    const generated = props.shot.takes.flatMap((t) =>
        t.media.filter((m) => m.collection === 'shot-image').map((m) => ({ id: m.id, url: m.url, label: 'Первый кадр · дубль ' + t.take_number })),
    );
    const characters = page.props.characters.flatMap((c) =>
        (c.references ?? [])
            .filter((r) => refs.has(r.id))
            .map((r) => ({ id: r.id, url: r.url, label: (c.character_name ?? 'Персонаж') + ' · версия ' + c.number + ' · ' + (r.label || r.view) })),
    );
    const assets = (page.props.series.assets ?? []).filter((a) => refs.has(a.id) && a.format === 'image');
    return [...generated, ...characters, ...assets];
});
const sound = computed(() => [
    ...(props.shot.camera?.direction?.cues ?? []).filter((cue) => cue.kind === 'sound').map((cue) => cue.text),
    ...(props.shot.dialogue ?? []).map((line) => line.text),
]);
const frame = computed(() => images.value.find((i) => i.id === frameId.value) ?? images.value[0]);

const awaiting = computed(() => props.take?.operations.find((op) => op.status === 'frame_review' && op.loopling_video && !op.cancel_requested_at));
async function save() {
    if (saving.value) return;
    saving.value = true;
    saveError.value = '';
    const sceneIndex = page.props.episode.current_revision?.scenes.findIndex((s) => s.id === props.params.scene) ?? -1;
    try {
        await shotRequest(route('shots.direction.save', props.params), {
            action: action.value,
            camera: camera.value,
            expected_version: baseVersion,
        });
        router.reload({
            onSuccess: (updated) => {
                const episode = (updated.props as unknown as EpisodeWorkspaceProps).episode;
                const next = episode.current_revision?.scenes[sceneIndex]?.shots.find((s) => s.position === props.shot.position);
                if (next) window.location.hash = 'shots/' + next.id;
            },
        });
    } catch (e) {
        saveError.value = (e as Error).message;
    } finally {
        saving.value = false;
    }
}
</script>
<template>
    <div class="shot-workspace grid min-w-0 gap-4 wrap-anywhere">
        <h2 class="text-xl font-semibold">{{ heading }}</h2>
        <nav class="flex flex-wrap gap-x-5 border-b" aria-label="Разделы плана">
            <button
                v-for="(label, key) in tabs"
                :key="key"
                type="button"
                class="text-muted-foreground hover:text-foreground aria-[current=page]:border-primary aria-[current=page]:text-foreground border-b-2 border-transparent py-2 text-sm font-medium"
                :aria-current="tab === key ? 'page' : undefined"
                @click="tab = key"
            >
                {{ label }}
            </button>
        </nav>
        <p v-if="loadError" role="alert">{{ loadError }} <Button variant="outline" @click="reload++">Повторить</Button></p>
        <div v-if="tab === 'spec'" class="quality-grid">
            <section class="studio-panel space-y-3">
                <h3>Постановка плана</h3>
                <form class="grid gap-3" @submit.prevent="save">
                    <label
                        >Действие<textarea
                            v-model="action"
                            class="border-input bg-background block min-h-24 w-full rounded-lg border p-3"
                            required
                            maxlength="5000"
                            :disabled="archived"
                        /></label
                    ><label>Камера<Input v-model="camera" maxlength="2000" :disabled="archived" /></label
                    ><Button type="submit" :disabled="saving || archived || !action.trim()">Сохранить черновик</Button>
                    <p v-if="saveError" role="alert">{{ saveError }}</p>
                </form>
            </section>
            <aside class="studio-panel space-y-3">
                <h3>Непрерывность</h3>
                <p v-if="loading" role="status">Загрузка…</p>
                <template v-for="(label, key) in { before: 'До плана', after: 'После плана' }" v-else :key="key"
                    ><strong>{{ label }}</strong>
                    <ul v-if="data?.state[key].length">
                        <li v-for="fact in data.state[key]" :key="fact.aspect + fact.subject">{{ fact.subject }} · {{ fact.value }}</li>
                    </ul>
                    <p v-else class="text-muted-foreground">Состояние не указано.</p></template
                >
                <dl class="space-y-2">
                    <div>
                        <dt class="font-semibold">Длительность</dt>
                        <dd>{{ (shot.duration_ms / 1000).toLocaleString('ru-RU') }} с</dd>
                    </div>
                    <div>
                        <dt class="font-semibold">Звук</dt>
                        <dd>{{ sound.join(' · ') || 'Реплики и звуковые события не указаны.' }}</dd>
                    </div>
                </dl>
                <p v-if="page.props.episode.current_revision?.id === params.revision" class="text-muted-foreground">
                    Редакция {{ page.props.episode.current_revision.number }}
                </p>
            </aside>
        </div>
        <div v-if="tab === 'frames'" class="quality-grid">
            <section class="studio-panel space-y-3">
                <h3>Стартовый кадр</h3>
                <img v-if="frame" :src="frame.url" :alt="frame.label" class="max-h-96 w-full object-contain" />
                <p v-else>{{ loading ? 'Загрузка…' : 'Кадр ещё не подготовлен.' }}</p>
            </section>
            <aside class="studio-panel space-y-3">
                <h3>Материал сериала</h3>
                <label v-if="frame"
                    >Кадр или версия референса<select
                        :value="frame.id"
                        class="w-full rounded-lg border"
                        @change="frameId = Number(($event.target as HTMLSelectElement).value)"
                    >
                        <option v-for="i in images" :key="i.id" :value="i.id">{{ i.label }}</option>
                    </select></label
                >
                <p v-if="frame && data?.unverified_rights_ids.includes(frame.id)">Права на этот материал требуют подтверждения.</p>
                <p v-else-if="!frame">Закреплённые изображения пока недоступны.</p>
            </aside>
        </div>
        <div v-if="tab === 'check'" class="quality-grid">
            <section class="studio-panel min-w-0">
                <h3>Запрос видео</h3>
                <ShotRequestJson v-if="data?.payload" :payload="data.payload" />
                <p v-else>{{ loading ? 'Подготовка запроса…' : 'Запрос пока не собран.' }}</p>
            </section>
            <aside class="studio-panel space-y-3">
                <h3>Проверки перед отправкой</h3>
                <p v-for="error in Object.values(data?.errors ?? {}).flat()" :key="error" role="alert">{{ error }}</p>
                <p v-if="data?.payload">
                    {{ data.estimate ? 'Оценка одной попытки · ' + usd(data.estimate.estimated_cents) : 'Стоимость попытки неизвестна.' }}
                </p>
                <p v-if="data?.source_location_warning" class="wrap-anywhere">{{ data.source_location_warning }}</p>
                <p v-if="data?.unverified_rights_ids.length">Уточните права на материалы №{{ data.unverified_rights_ids.join(', ') }}.</p>
                <p v-if="data?.missing_dialogue_delivery_lines?.length">
                    Добавьте подачу для реплик №{{ data.missing_dialogue_delivery_lines.join(', ') }}.
                </p>
                <details v-if="awaiting && take && !archived">
                    <summary>Внешний запуск через MCP</summary>
                    <VideoApprovalDialog :params="{ ...params, prompt: take.id, operation: awaiting.id }" :asset-id="null" />
                </details>
            </aside>
        </div>
        <div v-if="tab === 'takes'" class="takes-layout">
            <section class="studio-panel grid min-w-0 grid-cols-1 gap-4 wrap-anywhere">
                <slot />
                <ShotTakeAssessment
                    v-if="take?.generated && !archived"
                    :key="take.id"
                    :params="{ ...params, prompt: take.id }"
                    :duration="shot.duration_ms"
                    :assessment="data?.reviews[take.id]"
                    @saved="reload++"
                />
                <slot name="launch" />
                <slot name="technical" />
            </section>
            <slot name="history" />
        </div>
        <section v-if="tab === 'lab'" class="studio-panel min-w-0 space-y-4">
            <h3>Сравнение на одной сцене</h3>
            <label v-if="page.props.episode.current_revision?.id === params.revision" class="block"
                >План для сравнения
                <select class="block w-full rounded-lg border" :value="shot.id" @change="selectLabShot">
                    <optgroup v-for="scene in page.props.episode.current_revision.scenes" :key="scene.id" :label="scene.title">
                        <option v-for="item in scene.shots" :key="item.id" :value="item.id">
                            {{ item.position }} · {{ item.title || item.action }}
                        </option>
                    </optgroup>
                </select>
            </label>
            <p v-if="!data?.lab.length">{{ loading ? 'Загрузка…' : 'У этого плана пока нет дублей для сравнения.' }}</p>
            <div v-else class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr>
                            <th>Подготовка</th>
                            <th>Повторы</th>
                            <th>Пригодно</th>
                            <th>Стоимость видео</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="v in data.lab" :key="v.source_shot_id + '/' + v.preparation_hash">
                            <td>
                                {{ v.model ?? 'Модель неизвестна' }} · {{ v.resolution
                                }}<small class="block"
                                    >{{ v.animatic ? 'Аниматик' : v.reference_count ? 'Референсы · ' + v.reference_count : 'Первый кадр' }} · Редакция
                                    {{ v.revision_number }} · {{ v.preparation_hash.slice(0, 8) }}</small
                                >
                                <small class="block">{{ v.plan_type || 'Тип плана не указан' }} · Реплик — {{ v.dialogue_lines }}</small>
                            </td>
                            <td>
                                {{ v.repetitions }}
                                <small v-if="v.unconfirmed_attempts" class="block">Без подтверждения отправки · {{ v.unconfirmed_attempts }}</small>
                                <small v-if="!v.preparation_known" class="block">Параметры подготовки неполны</small>
                                <small v-else-if="v.repetitions > 1 && !v.opening_sha256" class="block"
                                    >Совпадение первого кадра не подтверждено</small
                                >
                            </td>
                            <td>
                                <template v-if="v.reviewed">
                                    {{ (v.usable_ms / 1000).toLocaleString('ru') }} из {{ (v.observed_ms / 1000).toLocaleString('ru') }} с
                                </template>
                                <template v-else-if="v.repetitions">Ожидает оценки</template>
                                <template v-else>Нет видео для оценки</template>
                                <small v-if="v.repetitions" class="block">Оценено {{ v.reviewed }} из {{ v.repetitions }}</small>
                            </td>
                            <td>
                                <span v-if="!v.repetitions">Нет подтверждённых отправок</span>
                                {{ v.charges.map((c) => (c.amount_e8 / 1e8).toLocaleString('ru') + ' ' + c.currency).join(', ')
                                }}<small v-if="v.takes_without_receipt || v.receipts_without_amount" class="block">{{
                                    v.charges.length ? 'Расходы подтверждены частично' : 'Стоимость неизвестна'
                                }}</small>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-if="data?.lab.some((v) => v.reviewed < 2)" class="text-muted-foreground text-sm">
                Для сравнения нужны как минимум два оценённых дубля каждого варианта.
            </p>
        </section>
    </div>
</template>
<style scoped>
.shot-workspace {
    container-type: inline-size;
}
.takes-layout {
    display: grid;
    gap: 1rem;
    align-items: start;
    grid-template-columns: minmax(0, 1fr);
}
.takes-layout :deep(.grid) {
    min-width: 0;
}
.takes-layout :deep(.grid > *) {
    min-width: 0;
}
.takes-layout :deep(.take-launch) {
    display: flex;
    flex-wrap: wrap;
    gap: 0.75rem;
    align-items: center;
    justify-content: space-between;
}
.takes-layout :deep([data-slot='button']),
.shot-workspace nav :deep(button) {
    height: auto;
    white-space: normal;
    max-width: 100%;
    overflow-wrap: anywhere;
}
.takes-layout :deep(summary) {
    cursor: pointer;
    padding-block: 0.75rem;
    color: var(--muted-foreground);
    font-size: 0.875rem;
}
.takes-layout :deep(summary:hover) {
    color: var(--foreground);
}
@container (min-width: 46rem) {
    .takes-layout {
        grid-template-columns: minmax(0, 1fr) minmax(14rem, 30%);
    }
}
@container (max-width: 32rem) {
    .takes-layout :deep(.take-launch > button) {
        width: 100%;
    }
}

.quality-grid {
    display: grid;
    gap: 1rem;
    align-items: start;
    min-width: 0;
}
@media (min-width: 1000px) {
    .quality-grid {
        grid-template-columns: minmax(0, 3fr) minmax(0, 2fr);
    }
}
th,
td {
    padding: 0.65rem 0.5rem;
    border-bottom: 1px solid var(--border);
}
</style>
