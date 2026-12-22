<script setup lang="ts">
import GenerationUsage from '@/components/billing/GenerationUsage.vue';
import { useFormApi } from '@/lib/api/useFormApi';
import InputError from '@/components/InputError.vue';
import ShotRequestJson from './ShotRequestJson.vue';
import { shotRequest } from '@/lib/api/shotQuality';
import { useRoute } from '@/composables/useRoute';
import ShotQualityWorkspace from './ShotQualityWorkspace.vue';
import ShotOperationControls from '@/components/episodes/ShotOperationControls.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import EpisodePreview from './EpisodePreview.vue';
import ShotGeneration from './ShotGeneration.vue';
import { keepShotLocation, takeStatus, preferredTake } from '@/lib/shotTakes';
import type { ContinuationSource, EpisodeRouteParams, ShotSummary, ShotTake } from '@/types/episodes';
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    shot: ShotSummary;
    params: EpisodeRouteParams;
    revisionId: number;
    approved: boolean;
    archived: boolean;
    projectEnabled: boolean;
    requestKey: string;
    selectedTakeIds: number[];
    sceneTitle?: string;
    number?: number;
    sourceOptions: ContinuationSource[];
}>();
const submitForm = useFormApi();
const params = { ...props.params, revision: props.revisionId, scene: props.shot.scene_id, shot: props.shot.id };
const cancelForm = useForm({});
const stopping = ref<number | null>(null);
const orderedTakes = computed(() => [...props.shot.takes].sort((left, right) => right.take_number - left.take_number));
const savedTakes = computed(() =>
    props.shot.takes
        .filter((take) => take.generated)
        .map((take) => String(take.take_number).padStart(2, '0'))
        .sort()
        .join(', '),
);
const viewedId = ref<number>();
const take = computed(() => orderedTakes.value.find((t) => t.id === viewedId.value) ?? preferredTake(orderedTakes.value));
const route = useRoute();
const payloads = ref<Record<number, Record<string, unknown>>>({});
const payloadErrors = ref<Record<number, string>>({});
async function showRequest(event: Event, id: number) {
    if (!(event.target as HTMLDetailsElement).open || payloads.value[id]) return;
    payloadErrors.value[id] = '';
    try {
        payloads.value[id] = await shotRequest(route('shots.takes.request', { ...params, prompt: id }));
    } catch (error) {
        payloadErrors.value[id] = (error as Error).message;
    }
}
const rejectedInputs = computed(() => take.value?.operations.flatMap((operation) => operation.rejected_inputs ?? []) ?? []);
const video = computed(() => take.value?.media.find((m) => m.collection === 'shot-video'));
const image = computed(() => take.value?.media.find((m) => m.collection === 'shot-image'));
const replacement = ref<string>();
watch(
    () => take.value?.id,
    () => {
        replacement.value = undefined;
    },
);
const opening = computed(() =>
    take.value?.operations.some((op) => op.status === 'frame_review') && replacement.value ? replacement.value : image.value?.url,
);
const approvedFrame = computed(() => take.value?.operations.find((op) => op.stage === 'video')?.approved_frame_media_id);
const heading = computed(
    () => 'Кадр ' + String(props.number ?? props.shot.position).padStart(2, '0') + ' · ' + (props.shot.title || props.shot.action),
);
const recoverDownload = computed(() => take.value?.operations.some((op) => op.can_retry_download));
function thumbnail(item: ShotTake) {
    return item.media.find((media) => media.collection === 'shot-image')?.url;
}
function stop(prompt: number) {
    if (cancelForm.processing || stopping.value !== prompt) return;
    submitForm(cancelForm, ['shots.cancel', { ...params, prompt }], {
        preserveScroll: true,
        preserveState: 'errors',
        onBeforeUpdate: keepShotLocation(props.shot.id),
        onSuccess: () => {
            stopping.value = null;
        },
    });
}
</script>

<template>
    <ShotQualityWorkspace class="shot-detail" :shot="shot" :take="take" :params="params" :archived="archived" :heading="heading">
        <template #default>
            <header class="flex min-w-0 flex-wrap items-center justify-between gap-2">
                <h3>{{ take ? 'Дубль ' + take.take_number : 'Первый дубль' }}</h3>
                <span v-if="take" class="text-muted-foreground text-sm" role="status">{{ takeStatus(take) }}</span>
            </header>
            <div v-if="rejectedInputs.length" role="alert" class="border-destructive/40 rounded-lg border p-3 text-sm">
                <strong>Seedance отклонил вложения дубля {{ take?.take_number }}</strong>
                <ul class="mt-1 list-disc ps-5">
                    <li v-for="label in rejectedInputs" :key="label">{{ label }}</li>
                </ul>
            </div>
            <EpisodePreview
                v-if="video"
                :key="video.id"
                :src="video.url"
                :poster="image?.url"
                timeline
                show-fullscreen
                :label="'Видео дубля ' + take?.take_number"
                player-label="Предпросмотр дубля"
                play-label="Воспроизвести дубль"
                pause-label="Приостановить дубль"
            />
            <Dialog v-else-if="opening"
                ><DialogTrigger as-child
                    ><button
                        class="frame-preview grid w-full max-w-full place-items-center overflow-hidden rounded-lg bg-black"
                        aria-label="Увеличить первый кадр"
                    >
                        <img :src="opening" alt="Первый кадр дубля" class="max-w-full object-contain" /></button
                ></DialogTrigger>
                <DialogContent :aria-describedby="undefined" class="sm:max-w-3xl"
                    ><DialogTitle>Первый кадр · дубль {{ take?.take_number }}</DialogTitle
                    ><img :src="opening" alt="Увеличенный первый кадр" class="max-h-[72dvh] w-full object-contain"
                /></DialogContent>
            </Dialog>
            <p v-else-if="take" class="bg-muted text-muted-foreground rounded-lg px-4 py-5 text-sm">
                {{ take.operations.some((op) => op.status === 'failed') ? 'Видео недоступно.' : 'Здесь появится готовый кадр или видео.' }}
            </p>
            <div v-if="take && !take.generated && !archived" class="grid min-w-0 gap-3">
                <ShotOperationControls :key="take.id" :take="take" :params="params" @replacement="replacement = $event" />
                <Dialog
                    v-if="
                        !archived &&
                        !take.generated &&
                        take.operations.some(
                            (item) =>
                                ['frame_review', 'planned', 'submitting', 'submitted', 'running'].includes(item.status) && !item.cancel_requested_at,
                        )
                    "
                    :open="stopping === take.id"
                    @update:open="
                        (open) => {
                            stopping = open ? take.id : null;
                        }
                    "
                >
                    <DialogTrigger as-child
                        ><Button type="button" variant="outline" class="justify-self-start">{{
                            take.operations.some((op) => op.status === 'frame_review') ? 'Отменить дубль' : 'Остановить генерацию'
                        }}</Button></DialogTrigger
                    >
                    <DialogContent class="studio-confirm" :show-close="false">
                        <DialogTitle>Остановить шаги дубля {{ String(take.take_number).padStart(2, '0') }}?</DialogTitle>
                        <DialogDescription>Уже отправленный запрос может завершиться у провайдера.</DialogDescription>
                        <dl>
                            <div class="studio-row">
                                <dt>Кадр</dt>
                                <dd>{{ sceneTitle }} · {{ String(number ?? shot.position).padStart(2, '0') }}</dd>
                            </div>
                            <div v-if="savedTakes" class="studio-row">
                                <dt>Сохранённые дубли</dt>
                                <dd>{{ savedTakes }} останутся доступны</dd>
                            </div>
                        </dl>
                        <InputError :message="Object.values(cancelForm.errors).join(' ')" />
                        <DialogFooter
                            ><Button type="button" variant="destructive" :disabled="cancelForm.processing" @click="stop(take.id)"
                                >Остановить шаги</Button
                            ><DialogClose as-child
                                ><Button type="button" variant="outline" :disabled="cancelForm.processing">Оставить в работе</Button></DialogClose
                            ></DialogFooter
                        >
                    </DialogContent>
                </Dialog>
            </div>
        </template>
        <template #launch>
            <ShotGeneration
                v-if="!archived && !recoverDownload"
                :shot="shot"
                :params="params"
                :source-options="sourceOptions"
                :request-key="requestKey"
                :approved="approved"
                :project-enabled="projectEnabled"
            />
        </template>
        <template #technical>
            <details v-if="take" :key="take.id" class="min-w-0 border-t text-sm" @toggle="showRequest($event, take.id)">
                <summary>Технические подробности</summary>
                <a v-if="approvedFrame" class="underline" :href="route('episodes.media.preview', [approvedFrame])">Открыть первый кадр видео</a>
                <ShotRequestJson v-if="payloads[take.id]" :payload="payloads[take.id]" />
                <p v-else role="status">{{ payloadErrors[take.id] || 'Загрузка запроса…' }}</p>
                <ul class="text-muted-foreground my-2">
                    <li v-for="operation in take.operations" :key="operation.id">
                        {{ operation.stage_label }} · {{ operation.status_label
                        }}<span v-if="operation.error_code"> · {{ operation.error_code }}</span>
                    </li>
                </ul>
                <template v-if="take.inputs?.prompt"
                    ><p>
                        {{ take.inputs.model }} · {{ take.inputs.duration }} с · изображения первого кадра:
                        {{ take.inputs.images.join(', ') || 'продолжение' }}
                    </p>
                    <p v-if="take.inputs.video_images.length">Дополнительные изображения для видео · {{ take.inputs.video_images.join(', ') }}</p>
                    <p v-for="speaker in take.inputs.speakers" :key="speaker.name">
                        {{ speaker.name }} · {{ speaker.sample ? 'образец №' + speaker.sample : 'описание' }}
                    </p>
                    <p v-if="payloadErrors[take.id]">Сохранённый промпт · {{ take.inputs.prompt }}</p>
                </template>

                <GenerationUsage :id="shot.id" kind="shot" />
            </details>
            <GenerationUsage v-else :id="shot.id" kind="shot" />
        </template>
        <template #history
            ><section class="studio-panel min-w-0">
                <h2>История дублей</h2>
                <p v-if="!orderedTakes.length" class="text-muted-foreground mt-3 text-sm">Здесь появятся готовые дубли.</p>
                <ul v-else class="mt-3 grid min-w-0 gap-1">
                    <li v-for="item in orderedTakes" :key="item.id">
                        <button
                            class="hover:bg-muted aria-pressed:bg-accent aria-pressed:text-accent-foreground flex min-h-12 w-full items-center gap-3 rounded-lg p-2 text-left text-sm"
                            :aria-pressed="item.id === take?.id"
                            @click="viewedId = item.id"
                        >
                            <img
                                v-if="thumbnail(item)"
                                :src="thumbnail(item)"
                                loading="lazy"
                                alt=""
                                class="h-14 w-10 shrink-0 rounded-md object-cover"
                            />
                            <span class="min-w-0 wrap-anywhere"
                                ><strong>Дубль {{ item.take_number }}</strong>
                                <span class="block text-xs">{{
                                    selectedTakeIds.includes(item.id) ? 'Принят в монтаж' : takeStatus(item)
                                }}</span></span
                            >
                        </button>
                    </li>
                </ul>
            </section>
        </template>
    </ShotQualityWorkspace>
</template>
<style scoped>
.frame-preview img {
    height: clamp(240px, 46dvh, 480px);
    width: auto;
}
.shot-detail :deep(.episode-preview video) {
    width: 100%;
    height: clamp(240px, 46dvh, 480px);
}
</style>
