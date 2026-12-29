<script setup lang="ts">
import { clock } from '@/lib/seriesStates';
import { Maximize, Pause, Play } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';

defineProps<{ src: string; label: string; poster?: string }>();
/** Время показа в миллисекундах. Пустое значение: просмотр ещё не начат. */
const emit = defineEmits<{ progress: [milliseconds: number | null] }>();
const root = useTemplateRef<HTMLElement>('root');
const video = useTemplateRef<HTMLVideoElement>('video');
const playing = ref(false);
const failed = ref(false);
const time = ref(0);
const duration = ref(0);
const position = computed(() => (duration.value ? (time.value / duration.value) * 100 : 0) + '%');
const action = computed(() => (playing.value ? 'Пауза' : 'Смотреть'));

function sync() {
    if (!video.value) return;
    duration.value = Number.isFinite(video.value.duration) ? video.value.duration : 0;
    time.value = video.value.currentTime;
    emit('progress', playing.value || time.value > 0 ? time.value * 1000 : null);
}
function changePlaying(value: boolean) {
    playing.value = value;
    sync();
}
async function toggle() {
    if (!video.value) return;
    if (!video.value.paused) {
        video.value.pause();
        return;
    }
    try {
        await video.value.play();
        failed.value = false;
    } catch (error) {
        // Быстрая пауза отменяет запуск и не является ошибкой файла.
        failed.value = !(error instanceof DOMException && error.name === 'AbortError');
    }
}
function seek(event: Event) {
    if (!video.value || !(event.target instanceof HTMLInputElement)) return;
    video.value.currentTime = Number(event.target.value);
    sync();
}
async function toggleFullscreen() {
    if (document.fullscreenElement) {
        await document.exitFullscreen();
        return;
    }
    if (root.value?.requestFullscreen) {
        await root.value.requestFullscreen().catch(() => undefined);
        return;
    }
    // iPhone открывает на весь экран только сам видеоэлемент.
    (video.value as (HTMLVideoElement & { webkitEnterFullscreen?: () => void }) | null)?.webkitEnterFullscreen?.();
}
// При серверном рендере метаданные могут загрузиться раньше подключения обработчиков.
onMounted(() => {
    if (video.value?.error) failed.value = true;
    else if (video.value && video.value.readyState > 0) sync();
});
onBeforeUnmount(() => video.value?.pause());
</script>

<template>
    <section ref="root" class="player" :aria-label="label">
        <div class="stage">
            <video
                ref="video"
                class="stage-video"
                :src="src"
                :poster="poster"
                :aria-label="label"
                preload="metadata"
                playsinline
                tabindex="-1"
                @loadedmetadata="sync"
                @durationchange="sync"
                @timeupdate="sync"
                @play="changePlaying(true)"
                @pause="changePlaying(false)"
                @ended="changePlaying(false)"
                @error="failed = true"
            />
            <button class="stage-button" type="button" :aria-label="action" @click="toggle">
                <span v-if="!playing" class="big-play"><Play aria-hidden="true" /></span>
            </button>
        </div>
        <p v-if="failed" class="player-error" role="alert">Не удалось воспроизвести видео.</p>
        <input
            class="seek"
            type="range"
            min="0"
            :max="duration"
            step="0.05"
            :value="time"
            :disabled="!duration"
            aria-label="Позиция воспроизведения"
            :aria-valuetext="clock(time * 1000) + ' из ' + clock(duration * 1000)"
            :style="{ '--position': position }"
            @input="seek"
        />
        <div class="controls">
            <button class="control" type="button" :aria-label="action" @click="toggle">
                <Pause v-if="playing" aria-hidden="true" /><Play v-else aria-hidden="true" />
            </button>
            <span>{{ clock(time * 1000) }} / {{ clock(duration * 1000) }}</span>
            <button class="control control-full" type="button" aria-label="На весь экран" @click="toggleFullscreen">
                <Maximize aria-hidden="true" />
            </button>
        </div>
    </section>
</template>

<style scoped>
/* Проигрыватель тёмный в обеих темах, поэтому его цвета не зависят от токенов. */
.player {
    overflow: hidden;
    width: 100%;
    border: 1px solid var(--border);
    border-radius: 12px;
    background: #111314;
    color: #d5d8d3;
}
.stage {
    position: relative;
    width: 100%;
    aspect-ratio: 9 / 16;
}
.stage-video {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: contain;
}
.stage-button {
    position: absolute;
    inset: 0;
    display: grid;
    place-items: center;
    width: 100%;
}
.player .stage-button:focus-visible {
    outline-color: #d3ed90;
    outline-offset: -4px;
}
.big-play {
    display: grid;
    place-items: center;
    width: 64px;
    height: 64px;
    border-radius: 50%;
    background: rgb(17 19 20 / 72%);
    color: #f6f4ed;
}
.big-play svg {
    width: 26px;
    height: 26px;
    fill: currentColor;
}
.player-error {
    padding: 8px 12px 0;
    font-size: 14px;
}
.seek {
    display: block;
    width: calc(100% - 24px);
    height: 24px;
    margin: 4px 12px 0;
    appearance: none;
    cursor: pointer;
    background: linear-gradient(to right, #d3ed90 0 var(--position), #4a5051 var(--position) 100%) center / 100% 4px no-repeat;
}
.seek:disabled {
    cursor: default;
}
.seek::-webkit-slider-thumb {
    appearance: none;
    width: 14px;
    height: 14px;
    border-radius: 50%;
    background: #d3ed90;
}
.seek::-moz-range-thumb {
    width: 14px;
    height: 14px;
    border: 0;
    border-radius: 50%;
    background: #d3ed90;
}
.player .seek:focus-visible {
    outline-color: #d3ed90;
    outline-offset: 0;
}
.controls {
    display: flex;
    align-items: center;
    gap: 4px;
    padding: 0 4px 4px;
    font: 14px var(--font-mono, monospace);
}
.control {
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border-radius: 8px;
}
.control-full {
    margin-left: auto;
}
.player .control:focus-visible {
    outline-color: #d3ed90;
    outline-offset: -3px;
}
.control svg {
    width: 18px;
    height: 18px;
}
.player:fullscreen {
    display: flex;
    flex-direction: column;
    border: 0;
    border-radius: 0;
}
.player:fullscreen .stage {
    flex: 1;
    min-height: 0;
    aspect-ratio: auto;
}
@media (max-width: 699px) {
    .stage {
        width: min(100%, calc(min(58vh, 520px) * 9 / 16));
        margin-inline: auto;
    }
    .player:fullscreen .stage {
        width: 100%;
    }
}
</style>
