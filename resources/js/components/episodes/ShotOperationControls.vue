<script setup lang="ts">
import { useFormApi } from '@/lib/api/useFormApi';
import { shotRequest, usd } from '@/lib/api/shotQuality';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { EpisodeRouteParams, ShotTake, EpisodeWorkspaceProps } from '@/types/episodes';
import type { SharedData } from '@/types';
import { useForm, usePage } from '@inertiajs/vue3';
import { Dialog, DialogContent, DialogTitle, DialogDescription, DialogTrigger } from '@/components/ui/dialog';
import { keepShotLocation } from '@/lib/shotTakes';
import { computed, ref, watch } from 'vue';
import { useRoute } from '@/composables/useRoute';

const props = defineProps<{ take: ShotTake; params: EpisodeRouteParams & { revision: number; scene: number; shot: number } }>();
const emit = defineEmits<{ replacement: [url?: string] }>();
const route = useRoute();
const reviewOpen = ref(false);

const submitForm = useFormApi();
const page = usePage<SharedData & EpisodeWorkspaceProps & { looplingLimits: Record<string, { label: string }> }>();
const frame = computed(() => props.take.operations.find((op) => op.status === 'frame_review' && !op.cancel_requested_at));
const references = computed(() => page.props.series.assets?.filter((asset) => asset.format === 'image' && asset.size < 5 * 1024 * 1024) ?? []);
interface LaunchQuote {
    input_hash: string;
    frame_sha256: string;
    payload_hash: string;
    estimate: { estimated_cents: number } | null;
    warnings_hash: string | null;
    payload: { model: string; duration: number; resolution: string };
    warnings: { missing_dialogue_delivery_lines?: number[]; newer_character_revisions?: unknown[] };
}
const approval = useForm({
    asset_id: null as number | null,
    approval: null as
        | null
        | (Pick<LaunchQuote, 'input_hash' | 'frame_sha256' | 'payload_hash'> & {
              asset_id: number | null;
              max_usd_cents: number;
              acknowledged_warnings_hash: string | null;
          }),
});
const quote = ref<LaunchQuote>();
const previewError = ref('');
const reload = ref(0);
watch(
    [() => frame.value?.id, () => approval.asset_id, reload],
    async ([operationId, asset], _, cleanup) => {
        emit('replacement', references.value.find((item) => item.id === asset)?.url);
        quote.value = undefined;
        previewError.value = '';
        approval.clearErrors();
        if (!operationId || !frame.value?.loopling_video) return;
        const controller = new AbortController();
        cleanup(() => controller.abort());
        try {
            const result = await shotRequest<LaunchQuote>(
                route('shots.submit-approval.preview', {
                    ...props.params,
                    prompt: props.take.id,
                    operation: operationId,
                    ...(asset === null ? {} : { _query: { asset_id: asset } }),
                }),
                undefined,
                controller.signal,
            );
            if (controller.signal.aborted) return;
            if (!result.estimate) previewError.value = 'Не удалось рассчитать стоимость видео.';
            else quote.value = result;
        } catch (error) {
            if (!controller.signal.aborted) previewError.value = (error as Error).message;
        }
    },
    { immediate: true },
);
function approveFrame() {
    const operation = frame.value;
    const preview = quote.value;
    if (!operation || approval.processing || (operation.loopling_video && !preview?.estimate)) return;
    approval.approval = preview?.estimate
        ? {
              input_hash: preview.input_hash,
              frame_sha256: preview.frame_sha256,
              payload_hash: preview.payload_hash,
              max_usd_cents: preview.estimate.estimated_cents,
              acknowledged_warnings_hash: preview.warnings_hash,
              asset_id: approval.asset_id,
          }
        : null;
    submitForm(approval, ['shots.frame.approve', { ...props.params, prompt: props.take.id, operation: operation.id }], {
        preserveScroll: true,
        preserveState: 'errors',
        onBeforeUpdate: keepShotLocation(props.params.shot),
    });
}
const resolveForm = useForm({ external_id: '', note: '' });
const retryForm = useForm({});
const abandonForm = useForm({ note: '', accept_unknown_outcome: false });
const unknown = computed(() => props.take.operations.find((operation) => operation.stage === 'video' && operation.status === 'submission_unknown'));
const unresolved = computed(() => props.take.operations.find((operation) => operation.status === 'submission_unknown'));
const canRetry = computed(() => props.take.operations.some((operation) => operation.can_retry_download));
const retrying = computed(() => props.take.operations.some((operation) => operation.retrying_download));
const failedDownload = computed(() => props.take.operations.some((operation) => operation.stage === 'download' && operation.status === 'failed'));
const resolveErrors = computed(() => Object.values(resolveForm.errors).join(' '));
const retryErrors = computed(() => Object.values(retryForm.errors).join(' '));
const abandonErrors = computed(() => Object.values(abandonForm.errors).join(' '));
function resolve() {
    if (unknown.value)
        submitForm(resolveForm, ['shots.resolve', { ...props.params, prompt: props.take.id, operation: unknown.value.id }], {
            preserveScroll: true,
            onBeforeUpdate: keepShotLocation(props.params.shot),
            preserveState: 'errors',
            onSuccess: () => {
                reviewOpen.value = false;
            },
        });
}
function retry() {
    submitForm(retryForm, ['shots.download.retry', { ...props.params, prompt: props.take.id }], {
        preserveScroll: true,
        onBeforeUpdate: keepShotLocation(props.params.shot),
        preserveState: 'errors',
    });
}
function abandon() {
    if (!unresolved.value) return;
    submitForm(abandonForm, ['shots.abandon', { ...props.params, prompt: props.take.id, operation: unresolved.value.id }], {
        preserveScroll: true,
        onBeforeUpdate: keepShotLocation(props.params.shot),
        preserveState: 'errors',
    });
}
</script>

<template>
    <div>
        <div v-if="frame" class="grid min-w-0 gap-3">
            <div v-if="previewError" class="grid gap-2" role="alert">
                {{ previewError }}<Button variant="outline" @click="reload++">Обновить стоимость</Button>
            </div>
            <p v-else-if="frame.loopling_video && !quote" role="status">Рассчитываем стоимость…</p>
            <template v-else>
                <p v-if="quote?.warnings.missing_dialogue_delivery_lines?.length">
                    Подача не указана для реплик №{{ quote.warnings.missing_dialogue_delivery_lines.join(', ') }}.
                </p>
                <p v-if="quote?.warnings.newer_character_revisions?.length">Есть обновлённые версии персонажей.</p>
                <div class="take-launch">
                    <div v-if="quote?.estimate">
                        <strong>{{ page.props.looplingLimits[quote.payload.model]?.label || quote.payload.model }}</strong>
                        <p class="text-muted-foreground text-sm">
                            {{ quote.payload.duration }} с · {{ quote.payload.resolution }} · до {{ usd(quote.estimate.estimated_cents) }}
                        </p>
                    </div>
                    <Button type="button" :disabled="approval.processing" @click="approveFrame">{{
                        approval.processing ? 'Запускаем…' : 'Запустить генерацию'
                    }}</Button>
                </div>
            </template>
            <div v-if="approval.hasErrors" role="alert">
                <InputError :message="Object.values(approval.errors).join(' ')" />
                <Button v-if="frame.loopling_video" variant="outline" @click="reload++">Обновить параметры</Button>
            </div>
            <details v-if="references.length" class="min-w-0 border-t text-sm">
                <summary>{{ approval.asset_id ? 'Выбран другой первый кадр' : 'Настройки генерации' }}</summary>
                <label class="mt-2 grid gap-2"
                    >Первый кадр для видео
                    <select v-model="approval.asset_id" :disabled="approval.processing" class="w-full rounded border p-2">
                        <option :value="null">Подготовленный кадр дубля</option>
                        <option v-for="asset in references" :key="asset.id" :value="asset.id">
                            {{ asset.label }}
                        </option>
                    </select></label
                >
            </details>
        </div>
        <div v-if="unresolved || canRetry || retrying || failedDownload" class="min-w-0 space-y-3">
            <Dialog v-if="unknown" v-model:open="reviewOpen"
                ><DialogTrigger as-child><Button>Проверить задачу</Button></DialogTrigger
                ><DialogContent>
                    <DialogTitle>Проверка задачи у провайдера</DialogTitle>
                    <DialogDescription>
                        Укажите идентификатор из кабинета провайдера, чтобы получить результат существующей задачи.
                    </DialogDescription>
                    <form class="mt-3 grid gap-3" @submit.prevent="resolve">
                        <div class="grid gap-2">
                            <Label :for="'provider-task-' + take.id">Идентификатор задачи</Label
                            ><Input
                                :id="'provider-task-' + take.id"
                                v-model="resolveForm.external_id"
                                required
                                maxlength="200"
                                :disabled="resolveForm.processing"
                            />
                        </div>
                        <div class="grid gap-2">
                            <Label :for="'task-note-' + take.id">Что проверено</Label
                            ><Input :id="'task-note-' + take.id" v-model="resolveForm.note" maxlength="1000" :disabled="resolveForm.processing" />
                        </div>
                        <InputError :message="resolveErrors" />
                        <div>
                            <Button type="submit" variant="outline" class="h-11" :disabled="resolveForm.processing"
                                >Проверить существующую задачу</Button
                            >
                        </div>
                    </form>
                </DialogContent></Dialog
            >
            <details v-if="unresolved" class="space-y-3">
                <summary class="cursor-pointer text-sm font-medium">Закрыть попытку после проверки</summary>
                <p class="text-muted-foreground mt-3 text-sm">
                    Проверьте историю задачи у провайдера. Он мог выполнить запрос и списать средства. После закрытия попытки можно создать новый
                    дубль.
                </p>
                <form class="mt-3 grid gap-3" @submit.prevent="abandon">
                    <div class="grid gap-2">
                        <Label :for="'abandon-note-' + take.id">Что проверено</Label>
                        <Input
                            :id="'abandon-note-' + take.id"
                            v-model="abandonForm.note"
                            required
                            maxlength="1000"
                            :disabled="abandonForm.processing"
                        />
                    </div>
                    <label class="flex min-h-11 cursor-pointer items-start gap-3 text-sm">
                        <input
                            v-model="abandonForm.accept_unknown_outcome"
                            type="checkbox"
                            required
                            class="mt-1 size-4 shrink-0"
                            :disabled="abandonForm.processing"
                        />
                        <span>Я проверил попытку. Результат остаётся неизвестным. За новый дубль провайдер может списать средства.</span>
                    </label>
                    <InputError :message="abandonErrors" />
                    <div>
                        <Button
                            type="submit"
                            variant="outline"
                            class="h-11"
                            :disabled="abandonForm.processing || !abandonForm.accept_unknown_outcome || !abandonForm.note.trim()"
                        >
                            Закрыть попытку
                        </Button>
                    </div>
                </form>
            </details>
            <div v-if="failedDownload" role="alert">
                <strong>Ошибка загрузки</strong>
                <p>Генерация завершена, но готовый файл не удалось скачать.</p>
            </div>
            <div v-if="retrying" role="status">
                <strong>Загрузка готового файла</strong>
                <p>Исходная задача сохранена.</p>
            </div>
            <form v-if="canRetry" class="space-y-3" @submit.prevent="retry">
                <p class="text-muted-foreground text-sm">Повтор использует существующий файл провайдера.</p>
                <InputError :message="retryErrors" /><Button type="submit" class="h-11" :disabled="retryForm.processing">Повторить загрузку</Button>
            </form>
        </div>
    </div>
</template>
