<script setup lang="ts">
import MaterialText from '@/components/series/MaterialText.vue';
import SoundWave from '@/components/series/SoundWave.vue';
import VideoPlayer from '@/components/series/VideoPlayer.vue';
import { dateLabel } from '@/lib/analytics';
import type { MaterialView } from '@/lib/seriesMaterials';
import { clock } from '@/lib/seriesStates';
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, X } from '@lucide/vue';
import { computed, onMounted, ref, useTemplateRef } from 'vue';

const props = defineProps<{
    items: MaterialView[];
    startKey?: string;
    character?: { name: string; role?: string | null; about?: string | null; href: string };
}>();
const emit = defineEmits<{ close: [] }>();
const dialog = useTemplateRef<HTMLDialogElement>('dialog');
const currentKey = ref(props.startKey);
const imageSize = ref<{ key: string; label: string }>();
const failedKey = ref<string>();
const index = computed(() =>
    Math.max(
        0,
        props.items.findIndex((item) => item.key === currentKey.value),
    ),
);
const item = computed<MaterialView | undefined>(() => props.items[index.value]);
const title = computed(() => props.character?.name ?? item.value?.title ?? 'Материал');

function turn(step: number) {
    if (props.items.length < 2) return;
    currentKey.value = props.items[(index.value + step + props.items.length) % props.items.length]?.key;
}
function onKeydown(event: KeyboardEvent) {
    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
    if (event.target instanceof Element && event.target.closest('input, audio, video')) return;
    event.preventDefault();
    turn(event.key === 'ArrowLeft' ? -1 : 1);
}
function readSize(event: Event) {
    if (item.value && event.target instanceof HTMLImageElement) {
        imageSize.value = { key: item.value.key, label: event.target.naturalWidth + ' × ' + event.target.naturalHeight };
    }
}
onMounted(() => dialog.value?.showModal());
</script>

<template>
    <dialog
        ref="dialog"
        class="viewer"
        aria-labelledby="viewer-title"
        @close="emit('close')"
        @keydown="onKeydown"
        @click="$event.target === dialog && dialog?.close()"
    >
        <div class="viewer-content">
            <header class="viewer-header">
                <h2 id="viewer-title" class="viewer-title">{{ title }}</h2>
                <button class="icon-button" type="button" aria-label="Закрыть просмотр" @click="dialog?.close()">
                    <X class="size-5" aria-hidden="true" />
                </button>
            </header>
            <div class="viewer-body">
                <div class="viewer-stage">
                    <p v-if="!item" class="viewer-message">Образов пока нет.</p>
                    <p v-else-if="failedKey === item.key" class="viewer-message" role="alert">Не удалось открыть файл.</p>
                    <img
                        v-else-if="item.format === 'image'"
                        :key="item.key"
                        class="viewer-image"
                        :src="item.url"
                        :alt="item.title"
                        @load="readSize"
                        @error="failedKey = item?.key"
                    />
                    <VideoPlayer v-else-if="item.format === 'video'" :key="item.key" class="viewer-player" :src="item.url" :label="item.title" />
                    <div v-else-if="item.format === 'audio'" class="listen">
                        <span class="art listen-art"><SoundWave :bars="36" /></span>
                        <audio
                            :key="item.key"
                            class="listen-audio"
                            controls
                            preload="metadata"
                            :src="item.url"
                            :aria-label="item.title"
                            @error="failedKey = item?.key"
                        />
                    </div>
                    <MaterialText v-else-if="item.format === 'json'" :key="item.key" :url="item.url" :label="item.title" />
                    <p v-else class="viewer-message">
                        Просмотр этого формата недоступен.
                        <a class="text-link" :href="item.url" target="_blank" rel="noopener noreferrer">Открыть файл</a>
                    </p>
                </div>
                <div class="viewer-info">
                    <div v-if="character">
                        <strong v-if="character.role" class="viewer-text">{{ character.role }}</strong>
                        <p v-if="character.about" class="viewer-text viewer-about">{{ character.about }}</p>
                        <Link class="text-link" :href="character.href">Все версии образа</Link>
                    </div>
                    <h3 v-if="character && item" class="viewer-text font-bold">{{ item.title }}</h3>
                    <dl v-if="item" class="facts text-sm">
                        <dt>Тип</dt>
                        <dd>{{ item.extension ? item.formatLabel + ', ' + item.extension : item.formatLabel }}</dd>
                        <template v-if="item.purpose">
                            <dt>Назначение</dt>
                            <dd>{{ item.purpose }}</dd>
                        </template>
                        <template v-if="item.durationMs">
                            <dt>Длительность</dt>
                            <dd>{{ clock(item.durationMs) }}</dd>
                        </template>
                        <template v-if="imageSize?.key === item.key">
                            <dt>Размер</dt>
                            <dd>{{ imageSize.label }}</dd>
                        </template>
                        <template v-if="item.character && !character">
                            <dt>Персонаж</dt>
                            <dd>{{ item.character }}</dd>
                        </template>
                        <template v-if="item.createdAt">
                            <dt>Добавлен</dt>
                            <dd>{{ dateLabel(item.createdAt) }}</dd>
                        </template>
                    </dl>
                    <div v-if="items.length > 1" class="viewer-steps" role="group" aria-label="Соседние материалы">
                        <button class="icon-button" type="button" aria-label="Предыдущий материал" @click="turn(-1)">
                            <ChevronLeft class="size-5" aria-hidden="true" />
                        </button>
                        <span class="note" aria-live="polite">{{ index + 1 }} из {{ items.length }}</span>
                        <button class="icon-button" type="button" aria-label="Следующий материал" @click="turn(1)">
                            <ChevronRight class="size-5" aria-hidden="true" />
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </dialog>
</template>

<style scoped>
.viewer {
    width: min(1040px, calc(100% - 48px));
    max-width: none;
    max-height: calc(100dvh - 48px);
    margin: auto;
    padding: 0;
    overflow: auto;
    overscroll-behavior: contain;
    border: 1px solid var(--border);
    border-radius: 12px;
    background: var(--card);
    color: var(--foreground);
}
.viewer::backdrop {
    background: rgb(0 0 0 / 54%);
}
.viewer-content {
    padding: 16px 20px 20px;
}
.viewer-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    margin-bottom: 14px;
}
.viewer-title {
    min-width: 0;
    overflow-wrap: anywhere;
}
.viewer-body {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 280px;
    gap: 24px;
    align-items: start;
}
.viewer-stage {
    display: grid;
    place-items: center;
    min-height: min(560px, 66dvh);
    overflow: hidden;
    border-radius: 10px;
    background: var(--muted);
}
.viewer-image {
    max-width: 100%;
    max-height: 66dvh;
}
.viewer-player {
    width: min(100%, calc((66dvh - 90px) * 9 / 16));
    margin: 8px 0;
}
.viewer-message {
    padding: 24px;
    text-align: center;
}
.listen {
    display: grid;
    gap: 20px;
    width: min(100% - 32px, 460px);
}
.listen-art {
    aspect-ratio: 16 / 9;
    border-radius: 10px;
}
.listen-audio {
    width: 100%;
}
.viewer-info {
    display: grid;
    gap: 16px;
    min-width: 0;
}
.viewer-text {
    overflow-wrap: anywhere;
}
.viewer-about {
    max-height: 40dvh;
    overflow-y: auto;
    white-space: pre-line;
}
.viewer-steps {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
@media (max-width: 699px) {
    .viewer {
        width: calc(100% - 16px);
        max-height: calc(100dvh - 16px);
    }
    .viewer-content {
        padding: 10px 14px 16px;
    }
    .viewer-body {
        grid-template-columns: minmax(0, 1fr);
        gap: 16px;
    }
    .viewer-stage {
        min-height: 200px;
    }
    .viewer-image {
        max-height: 56dvh;
    }
    .viewer-player {
        width: min(100%, calc((56dvh - 90px) * 9 / 16));
    }
    .listen {
        margin: 16px 0;
    }
}
</style>
