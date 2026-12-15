<script setup lang="ts">
import { ref, computed, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { shotRequest, type TakeAssessment, type TakeInspection } from '@/lib/api/shotQuality';
import { useRoute } from '@/composables/useRoute';
const props = defineProps<{
    params: { series: number; episode: number; revision: number; scene: number; shot: number; prompt: number };
    assessment?: TakeAssessment;
    duration: number;
}>();
const emit = defineEmits<{ saved: [] }>();
const route = useRoute();
const decision = ref('accepted'),
    evidence = ref(''),
    kind = ref('motion'),
    start = ref(0),
    end = ref(props.duration),
    usableStart = ref(0),
    usableEnd = ref(props.duration),
    certainty = ref(1);
const kinds = {
    identity: 'Внешность',
    anatomy: 'Анатомия',
    motion: 'Движение',
    continuity: 'Непрерывность',
    articulation: 'Артикуляция',
    audio: 'Звук',
    staging: 'Постановка',
    other: 'Другое',
};
const decisions: Record<string, string> = { accepted: 'Принят полностью', rejected: 'Отклонён', partial: 'Принят частично' };
const busy = ref(false),
    message = ref(''),
    fragment = ref(''),
    localVersion = ref<number>(),
    requestId = ref(''),
    lastBody = ref('');
const inspection = ref<TakeInspection>();
const inspectRange = ref(false);
const rangeStart = ref(0);
const rangeEnd = ref(props.duration);
const videoDuration = ref<number>();
watch([inspectRange, rangeStart, rangeEnd], () => {
    inspection.value = undefined;
});
const orderLabels = {
    observed_in_order: 'На выбранных кадрах действия видны в заданном порядке.',
    response_before_prerequisite: 'Ответное движение видно раньше первого действия.',
    insufficient_evidence: 'По выбранным кадрам порядок действий определить не удалось.',
};
const version = computed(() => Math.max(localVersion.value ?? 0, props.assessment?.version ?? 0));
async function save() {
    if (busy.value) return;
    const partial = decision.value === 'partial';
    const body = {
        expected_version: version.value,
        decision: decision.value,
        defects:
            decision.value === 'accepted'
                ? []
                : [{ start_ms: start.value, end_ms: end.value, kind: kind.value, evidence: evidence.value, confidence: certainty.value }],
        usable_intervals: partial ? [{ start_ms: usableStart.value, end_ms: usableEnd.value }] : [],
    };
    if (lastBody.value !== JSON.stringify(body)) {
        lastBody.value = JSON.stringify(body);
        requestId.value = crypto.randomUUID();
    }
    busy.value = true;
    message.value = '';
    fragment.value = '';
    try {
        const result = await shotRequest<{ version: number }>(route('shots.reviews.store', props.params), { ...body, request_id: requestId.value });
        localVersion.value = result.version;
        message.value = 'Оценка сохранена.';
        emit('saved');
    } catch (e) {
        message.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
}
async function exportClip(index: number) {
    if (!props.assessment?.human_version || busy.value) return;
    busy.value = true;
    message.value = '';
    try {
        const result = await shotRequest<{ preview: string }>(
            route('shots.fragments.store', { ...props.params, version: props.assessment.human_version, interval: index }),
            {},
        );
        fragment.value = result.preview;
    } catch (e) {
        message.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
}
async function inspect() {
    if (busy.value) return;
    busy.value = true;
    message.value = '';
    inspection.value = undefined;
    try {
        const body = inspectRange.value ? { inspection_window: { start_ms: rangeStart.value, end_ms: rangeEnd.value } } : {};
        inspection.value = await shotRequest<TakeInspection>(route('shots.inspection', props.params), body);
        videoDuration.value = inspection.value.duration_ms;
    } catch (e) {
        message.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
}
</script>
<template>
    <section class="studio-panel min-w-0 space-y-4">
        <h2>Оценка дубля</h2>
        <p v-if="assessment?.decision">Решение владельца · {{ decisions[assessment.decision] }}</p>
        <p v-for="d in assessment?.observations?.defects" :key="d.start_ms + '-' + d.evidence">
            {{ d.start_ms }}–{{ d.end_ms }} мс · {{ d.evidence }}
        </p>
        <form class="grid gap-3" @submit.prevent="save">
            <label
                >Решение<select v-model="decision" class="w-full rounded-lg border">
                    <option value="accepted">Принять полностью</option>
                    <option value="partial">Частично принять</option>
                    <option value="rejected">Отклонить</option>
                </select></label
            >
            <template v-if="decision !== 'accepted'"
                ><label
                    >Дефект<select v-model="kind" class="w-full rounded-lg border">
                        <option v-for="(label, key) in kinds" :key="key" :value="key">{{ label }}</option>
                    </select></label
                ><label>Что видно или слышно<Input v-model="evidence" required maxlength="1000" /></label>
                <div class="grid grid-cols-2 gap-2">
                    <label>Начало дефекта, мс<Input v-model.number="start" type="number" min="0" required /></label
                    ><label>Конец дефекта, мс<Input v-model.number="end" type="number" :min="start + 1" required /></label>
                </div>
                <label>Уверенность<Input v-model.number="certainty" type="number" min="0" max="1" step="0.01" required /></label
            ></template>
            <div v-if="decision === 'partial'" class="grid grid-cols-2 gap-2">
                <label>Годен с, мс<Input v-model.number="usableStart" type="number" min="0" required /></label
                ><label>Годен до, мс<Input v-model.number="usableEnd" type="number" :min="usableStart + 1" required /></label>
            </div>
            <Button type="submit" :disabled="busy || !assessment">Сохранить оценку</Button>
        </form>
        <Button
            v-for="(span, index) in assessment?.observations?.usable_intervals"
            :key="index"
            variant="outline"
            :disabled="busy"
            @click="exportClip(index)"
            >Сохранить фрагмент {{ span.start_ms }}–{{ span.end_ms }} мс</Button
        >
        <a v-if="fragment" class="block underline" :href="fragment">Открыть сохранённый фрагмент</a>
        <form class="grid gap-3" @submit.prevent="inspect">
            <label class="flex min-h-11 items-center gap-2">
                <input v-model="inspectRange" type="checkbox" class="m-0 size-4 shrink-0" :disabled="busy" />
                <span>Проверить интервал</span>
            </label>
            <template v-if="inspectRange">
                <label
                    >Начало, мс<Input
                        v-model.number="rangeStart"
                        type="number"
                        min="0"
                        :max="videoDuration === undefined ? undefined : videoDuration - 1"
                        step="1"
                        :disabled="busy"
                        required
                /></label>
                <label
                    >Конец, мс<Input
                        v-model.number="rangeEnd"
                        type="number"
                        :min="Number(rangeStart) + 1"
                        :max="videoDuration"
                        step="1"
                        :disabled="busy"
                        required
                /></label>
            </template>
            <Button class="justify-self-start" type="submit" variant="outline" :disabled="busy">Проверить дубль</Button>
        </form>
        <div aria-live="polite" class="space-y-2 wrap-anywhere">
            <template v-if="inspection">
                <p v-if="!inspection.findings.length && !inspection.action_order">Инспектор не отметил дефектов на выбранных кадрах.</p>
                <ul v-if="inspection.findings.length">
                    <li v-for="f in inspection.findings" :key="f.evidence">{{ f.frame_ms === null ? '' : f.frame_ms + ' мс · ' }}{{ f.evidence }}</li>
                </ul>
                <template v-if="inspection.action_order">
                    <p>{{ orderLabels[inspection.action_order.status] }}</p>
                    <p>{{ inspection.action_order.prerequisite }} → {{ inspection.action_order.response }}</p>
                    <ul v-if="inspection.action_order.observations.length">
                        <li v-for="item in inspection.action_order.observations" :key="item.frame_ms">
                            {{ item.frame_ms }} мс · {{ item.evidence }}
                        </li>
                    </ul>
                </template>
                <template v-if="inspection.shot_transitions?.checked">
                    <p v-if="inspection.shot_transitions.candidates === null">Проверка резких переходов недоступна.</p>
                    <p v-for="cut in inspection.shot_transitions.candidates ?? []" :key="'cut-' + cut.frame_ms">
                        {{ cut.frame_ms }} мс · Резкое изменение изображения. {{ cut.possible_flash ? 'Возможна вспышка.' : 'Возможна склейка.' }}
                        <template v-if="inspection.shot_transitions.continuous_take === true">По постановке кадр непрерывный.</template>
                    </p>
                </template>
                <p v-if="inspection.speech_evidence?.transcript_available && !inspection.speech_evidence.gaps_rechecked">
                    Пробелы в расшифровке отдельно не проверялись. В них может быть пропущена речь.
                </p>
                <p v-for="repeat in inspection.dialogue_repetitions" :key="'repeat-' + repeat.after_line + '-' + repeat.start_ms">
                    После реплики №{{ repeat.after_line }} повторно распознано слово «{{ repeat.word }}» ({{ repeat.start_ms }}–{{ repeat.end_ms }}
                    мс).
                </p>
                <p v-for="line in inspection.dialogue_timing" :key="'timing-' + line.line">
                    Реплика №{{ line.line }} · по плану {{ line.planned_start_ms }}–{{ line.planned_end_ms }} мс.
                    <template v-if="line.observed_start_ms !== null && line.observed_end_ms !== null">
                        По распознанным словам {{ line.observed_start_ms }}–{{ line.observed_end_ms }} мс.
                        {{ line.status === 'outside_window' ? 'Расхождение превышает 250 мс.' : 'Обе границы в пределах допуска 250 мс.' }}
                    </template>
                    <template v-else-if="line.status === 'transcript_unavailable'">Для проверки времени нужна расшифровка со временем слов.</template>
                    <template v-else>По расшифровке не удалось однозначно определить границы реплики.</template>
                </p>
                <p v-for="line in inspection.dialogue_acoustics" :key="line.line">
                    Реплика №{{ line.line }} · окончание по плану {{ line.planned_end_ms }} мс.
                    <template v-if="line.status === 'candidate'"
                        >Звук затихает около {{ line.candidate_end_ms }} мс. Проверьте окончание на слух.</template
                    >
                    <template v-else-if="line.status === 'audio_unavailable'">Звуковая дорожка недоступна.</template>
                    <template v-else>В записи не удалось выделить окончание звука.</template>
                </p>
            </template>
        </div>
        <p role="status" aria-live="polite">{{ message }}</p>
    </section>
</template>
