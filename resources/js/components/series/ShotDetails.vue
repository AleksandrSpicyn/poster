<script setup lang="ts">
import ShotStrip from '@/components/series/ShotStrip.vue';
import ShotTakes from '@/components/series/ShotTakes.vue';
import StatusBadge from '@/components/series/StatusBadge.vue';
import StepNav from '@/components/series/StepNav.vue';
import VideoPlayer from '@/components/series/VideoPlayer.vue';
import type { ShotView } from '@/lib/episodeView';
import { computed } from 'vue';

const props = defineProps<{ shots: ShotView[]; shot: ShotView; takeNumber?: number }>();
const emit = defineEmits<{ replace: [event: MouseEvent, hash: string] }>();
const take = computed(() => props.shot.takes.find((item) => item.number === props.takeNumber) ?? props.shot.main);
function shotHash(shot?: ShotView) {
    return shot ? '#shots/' + shot.id : undefined;
}
const waiting = computed(() => {
    if (!take.value) return { title: 'Дублей пока нет', text: 'Видео появится здесь после создания.' };
    if (take.value.state === 'work') return { title: 'Видео создаётся', text: 'Готовый дубль появится здесь сам.' };
    if (take.value.state === 'check') return { title: 'Результат неизвестен', text: 'Сервис не подтвердил создание этого дубля.' };
    if (take.value.state === 'failed') return { title: 'Дубль не получился', text: 'Видео этого дубля нет.' };
    return { title: 'Видео пока нет', text: take.value.label };
});
</script>

<template>
    <div>
        <div class="heading-row">
            <div class="heading-text">
                <h1 tabindex="-1">{{ shot.title ?? 'Кадр ' + shot.number }}</h1>
                <StatusBadge :state="shot.state" :label="shot.label" />
            </div>
            <StepNav
                label="Соседние кадры"
                previous-label="Предыдущий кадр"
                next-label="Следующий кадр"
                :position="shot.number"
                :total="shots.length"
                :previous="shotHash(shots[shot.number - 2])"
                :next="shotHash(shots[shot.number])"
            />
        </div>
        <div class="watch">
            <div>
                <VideoPlayer
                    v-if="take?.video"
                    :key="take.video.id"
                    :src="take.video.url"
                    :poster="take.image?.url"
                    :label="'Кадр ' + shot.number + ', дубль ' + take.number"
                />
                <div v-else class="pending">
                    <h2>{{ waiting.title }}</h2>
                    <p>{{ waiting.text }}</p>
                </div>
            </div>
            <div>
                <p v-if="shot.action" class="lead">{{ shot.action }}</p>
                <blockquote v-if="shot.lines.length" class="quote">
                    <div v-for="(line, index) in shot.lines" :key="index">
                        <p>{{ line.text }}</p>
                        <p v-if="line.delivery?.trim()" class="delivery">Подача: {{ line.delivery.trim() }}</p>
                    </div>
                </blockquote>
                <ShotTakes v-if="shot.takes.length" :shot="shot" :selected-id="take?.id" @select="(event, hash) => emit('replace', event, hash)" />
            </div>
        </div>
        <ShotStrip :shots="shots" :current-id="shot.id" />
    </div>
</template>

<style scoped>
.quote {
    display: grid;
    gap: 8px;
    max-width: 60ch;
    margin-bottom: 24px;
    padding-left: 14px;
    border-left: 3px solid var(--primary);
    overflow-wrap: anywhere;
}
.delivery {
    margin-top: 2px;
    color: var(--muted-foreground);
    font-size: 14px;
}
</style>
