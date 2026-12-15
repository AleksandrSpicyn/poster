<script setup lang="ts">
import { computed, ref, watch, nextTick } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { shotRequest, usd } from '@/lib/api/shotQuality';
import ShotRequestJson from './ShotRequestJson.vue';
import { usePage } from '@inertiajs/vue3';
import { useRoute } from '@/composables/useRoute';

const props = defineProps<{
    params: { series: number; episode: number; revision: number; scene: number; shot: number; prompt: number; operation: number };
    assetId: number | null;
}>();
const route = useRoute();
const page = usePage<{ project: { id: number } }>();
interface Preview {
    active_approval: Grant | null;
    previous_expired: boolean;
    input_hash: string;
    frame_sha256: string;
    payload_hash: string;
    frame_media_id: number;
    payload: Record<string, unknown>;
    estimate: { estimated_cents: number } | null;
    warnings_hash: string | null;
    warnings: {
        missing_dialogue_delivery_lines?: number[];
        unverified_rights_ids?: number[];
        newer_character_revisions?: unknown[];
        frame_rights_unknown?: boolean;
    };
}
interface Grant {
    hash: string;
    max_usd_cents: number;
    id: string;
    expires_at: number;
}
const open = ref(false),
    confirm = ref(false),
    showJson = ref(false),
    busy = ref(false),
    acknowledged = ref(false);
const preview = ref<Preview>(),
    grant = ref<Grant>(),
    message = ref(''),
    limit = ref(''),
    reload = ref(0);
watch(grant, (value, _, cleanup) => {
    if (!value) return;
    const timer = window.setTimeout(
        () => {
            grant.value = undefined;
            reload.value++;
        },
        Math.max(0, value.expires_at * 1000 - Date.now()),
    );
    cleanup(() => window.clearTimeout(timer));
});
const statusElement = ref<HTMLElement>();
const cents = computed(() => Math.round(Number(limit.value) * 100));
const canIssue = computed(
    () =>
        !!preview.value?.estimate &&
        Number.isSafeInteger(cents.value) &&
        cents.value >= preview.value.estimate.estimated_cents &&
        (!preview.value.warnings_hash || acknowledged.value) &&
        !busy.value &&
        !grant.value,
);
watch([open, () => props.assetId, () => props.params.operation, reload], async ([visible], _, cleanup) => {
    const controller = new AbortController();
    cleanup(() => controller.abort());
    preview.value = undefined;
    grant.value = undefined;
    confirm.value = false;
    showJson.value = false;
    message.value = '';
    acknowledged.value = false;
    if (!visible) return;
    try {
        const data = await shotRequest<Preview>(
            route('shots.submit-approval.preview', { ...props.params, ...(props.assetId === null ? {} : { _query: { asset_id: props.assetId } }) }),
            undefined,
            controller.signal,
        );
        if (controller.signal.aborted) return;
        preview.value = data;
        grant.value = data.active_approval ?? undefined;
        if (data.previous_expired) message.value = 'Срок предыдущего разрешения истёк. Проверьте параметры ещё раз.';
        limit.value = data.estimate ? (data.estimate.estimated_cents / 100).toFixed(2) : '';
    } catch (e) {
        if (!controller.signal.aborted) message.value = (e as Error).message;
    }
});
async function issue() {
    const p = preview.value;
    if (!p || !canIssue.value) return;
    busy.value = true;
    try {
        grant.value = await shotRequest<Grant>(route('shots.submit-approval', props.params), {
            input_hash: p.input_hash,
            frame_sha256: p.frame_sha256,
            payload_hash: p.payload_hash,
            asset_id: props.assetId,
            max_usd_cents: cents.value,
            acknowledged_warnings_hash: p.warnings_hash,
        });
    } catch (e) {
        message.value = (e as Error).message;
        preview.value = undefined;
    } finally {
        confirm.value = false;
        busy.value = false;
        await nextTick();
        statusElement.value?.focus();
    }
}
</script>
<template>
    <Dialog
        :open="open"
        @update:open="
            (v) => {
                if (!busy) open = v;
            }
        "
    >
        <DialogTrigger as-child><Button type="button" variant="outline">Согласовать один запуск</Button></DialogTrigger>
        <DialogContent class="max-h-[90dvh] overflow-y-auto sm:max-w-3xl" @keydown.esc.stop.prevent="!busy && (open = false)">
            <DialogTitle>{{ confirm ? 'Разрешить один запуск?' : 'Согласование дубля' }}</DialogTitle>
            <DialogDescription>Дубль №{{ params.prompt }} · разрешение на одну видеогенерацию</DialogDescription>
            <p v-if="message" role="alert">{{ message }}</p>
            <div v-if="grant" ref="statusElement" tabindex="-1" role="status" class="space-y-3">
                <p>
                    Разрешение выдано на один запуск до {{ new Date(grant.expires_at * 1000).toLocaleTimeString('ru') }}. Лимит
                    {{ usd(grant.max_usd_cents) }}.
                </p>
                <details>
                    <summary>Параметры разрешения для MCP</summary>
                    <ShotRequestJson
                        label="Параметры разрешения для MCP"
                        :payload="{
                            project_id: page.props.project.id,
                            series_id: params.series,
                            shot_id: params.shot,
                            operation_id: params.operation,
                            approval_id: grant.id,
                            snapshot_hash: grant.hash,
                        }"
                    />
                </details>
                <details v-if="preview">
                    <summary>Посмотреть запрос видео</summary>
                    <ShotRequestJson :payload="preview.payload" />
                </details>
            </div>
            <template v-else-if="confirm && preview"
                ><p>Один запуск {{ preview.payload.model }} с лимитом {{ usd(cents) }}. Разрешение действует 15 минут для этого кадра и запроса.</p>
                <div class="flex flex-wrap gap-2">
                    <Button variant="outline" :disabled="busy" @click="confirm = false">Вернуться</Button
                    ><Button :disabled="busy" @click="issue">Разрешить один запуск</Button>
                </div></template
            >
            <div v-else-if="preview" class="grid min-w-0 items-start gap-5 sm:grid-cols-2">
                <section class="min-w-0 space-y-3">
                    <h3>Первый кадр</h3>
                    <img
                        :src="route('episodes.media.preview', [preview.frame_media_id])"
                        alt="Первый кадр согласуемого дубля"
                        class="max-h-72 w-full rounded-lg object-contain"
                    /><Button variant="outline" :aria-expanded="showJson" @click="showJson = !showJson">{{
                        showJson ? 'Скрыть запрос' : 'Посмотреть запрос'
                    }}</Button>
                </section>
                <section class="min-w-0 space-y-3">
                    <h3>Разрешение на видеогенерацию</h3>
                    <dl class="text-sm">
                        <dt>Модель</dt>
                        <dd>{{ preview.payload.model }}</dd>
                        <dt>Формат</dt>
                        <dd>{{ preview.payload.duration }} с · {{ preview.payload.resolution }} · {{ preview.payload.aspect_ratio }}</dd>
                        <dt>Расчётная стоимость</dt>
                        <dd>{{ preview.estimate ? usd(preview.estimate.estimated_cents) : 'Стоимость неизвестна' }}</dd>
                        <dt>Срок разрешения</dt>
                        <dd>15 минут</dd>
                    </dl>
                    <label class="grid gap-1">Максимальная сумма, USD<Input v-model="limit" type="number" min="0.01" step="0.01" /></label>
                    <div v-if="preview.warnings_hash" class="space-y-2 text-sm">
                        <p v-if="preview.warnings.unverified_rights_ids?.length">
                            Уточните права на материалы №{{ preview.warnings.unverified_rights_ids.join(', ') }}.
                        </p>
                        <p v-if="preview.warnings.newer_character_revisions?.length">Есть новые версии персонажей.</p>
                        <p v-if="preview.warnings.frame_rights_unknown">Права на выбранный кадр требуют проверки.</p>
                        <p v-if="preview.warnings.missing_dialogue_delivery_lines?.length">
                            Подача не указана для реплик №{{ preview.warnings.missing_dialogue_delivery_lines.join(', ') }}.
                        </p>
                        <label><input v-model="acknowledged" type="checkbox" /> Подтверждаю предупреждения для этого запуска</label>
                    </div>
                    <Button :disabled="!canIssue" @click="confirm = true">Согласовать один запуск</Button>
                </section>
                <ShotRequestJson v-if="showJson" class="sm:col-span-2" :payload="preview.payload" />
            </div>
            <Button v-else-if="message" variant="outline" @click="reload++">Обновить запрос</Button>
            <p v-else role="status">Загрузка запроса…</p>
        </DialogContent></Dialog
    >
</template>
