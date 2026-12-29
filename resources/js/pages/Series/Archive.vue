<script setup lang="ts">
import PageLinks from '@/components/series/PageLinks.vue';
import SeriesPage from '@/components/series/SeriesPage.vue';
import { useRoute } from '@/composables/useRoute';
import type { PaginatedResource, PromptSummary } from '@/types/content';
import { ChevronDown, Play } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';

const props = defineProps<{ prompts: PaginatedResource<PromptSummary> }>();
const route = useRoute();
const activeId = ref<number>();
const failedId = ref<number>();
const clips = computed(() =>
    props.prompts.data.map((prompt) => {
        const text = prompt.title.trim() || 'Ролик ' + prompt.id;
        const line = text.replace(/\s+/g, ' ');
        return { prompt, text, line, label: line.length > 80 ? line.slice(0, 80).trimEnd() + '…' : line };
    }),
);

/** Файл запрашивается только после нажатия, одновременно открыт один ролик. */
async function watch(id: number) {
    failedId.value = undefined;
    activeId.value = id;
    await nextTick();
    document.getElementById('archive-video-' + id)?.focus({ preventScroll: true });
}
function fail(id: number) {
    if (activeId.value !== id) return;
    activeId.value = undefined;
    failedId.value = id;
}
</script>

<template>
    <SeriesPage title="Архив" :back="{ title: 'Сериалы', href: route('series.index') }">
        <h1>Архив</h1>
        <ul v-if="clips.length" class="clips" aria-label="Ролики">
            <li v-for="{ prompt, text, line, label } in clips" :key="prompt.id" class="clip" :class="{ 'clip-active': activeId === prompt.id }">
                <div class="art art-vertical clip-art">
                    <video
                        v-if="prompt.url && activeId === prompt.id"
                        :id="'archive-video-' + prompt.id"
                        class="art-media clip-video"
                        :src="prompt.url"
                        :aria-label="label"
                        controls
                        autoplay
                        playsinline
                        preload="metadata"
                        tabindex="0"
                        @error="fail(prompt.id)"
                    />
                    <button v-else-if="prompt.url" class="clip-watch" type="button" :aria-label="'Смотреть: ' + label" @click="watch(prompt.id)">
                        <span class="clip-play"><Play aria-hidden="true" /></span>
                    </button>
                    <div v-else class="clip-empty">
                        <strong>Результата нет</strong>
                        <span v-if="prompt.stage !== 'ready'" class="note">{{ prompt.stage_label }}</span>
                    </div>
                </div>
                <p v-if="failedId === prompt.id" class="clip-error" role="alert">Не удалось открыть видео. Нажмите на ролик ещё раз.</p>
                <details class="clip-details">
                    <summary class="clip-summary">
                        <span class="clip-title">{{ line }}</span>
                        <ChevronDown class="clip-chevron" aria-hidden="true" />
                    </summary>
                    <p class="clip-text" tabindex="0">{{ text }}</p>
                </details>
            </li>
        </ul>
        <div v-else class="empty-box">
            <h2>Роликов пока нет</h2>
            <p>В архиве нет отдельных коротких роликов.</p>
        </div>
        <PageLinks label="Страницы архива" :page="prompts" />
    </SeriesPage>
</template>

<style scoped>
.clips {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: 24px 16px;
    align-items: start;
    margin-top: 16px;
}
.clip {
    min-width: 0;
}
.clip-art {
    border: 1px solid var(--border);
}
.clip-video {
    background: #111314;
}
.clip-art .clip-video {
    object-fit: contain;
}
.clip-watch {
    position: absolute;
    inset: 0;
    display: grid;
    place-items: center;
    width: 100%;
    border-radius: inherit;
    cursor: pointer;
}
.clip-watch:focus-visible,
.clip-video:focus-visible {
    outline: 3px solid var(--ring);
    outline-offset: -4px;
}
.clip-play {
    display: grid;
    place-items: center;
    width: 64px;
    height: 64px;
    border-radius: 50%;
    background: rgb(17 19 20 / 82%);
    color: #f6f4ed;
}
.clip-watch:hover .clip-play {
    background: #111314;
}
.clip-play svg {
    width: 26px;
    height: 26px;
    fill: currentColor;
}
.clip-empty {
    position: absolute;
    inset: 0;
    display: grid;
    align-content: center;
    gap: 4px;
    padding: 16px;
    text-align: center;
}
.clip-error {
    margin-top: 8px;
    font-size: 14px;
    line-height: 20px;
}
.clip-summary {
    display: flex;
    align-items: center;
    gap: 8px;
    min-height: 44px;
    border-radius: 8px;
    list-style: none;
    cursor: pointer;
}
.clip-summary::-webkit-details-marker {
    display: none;
}
.clip-title {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    font-size: 15px;
    line-height: 21px;
    font-weight: 700;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.clip-chevron {
    flex-shrink: 0;
    width: 18px;
    height: 18px;
    color: var(--muted-foreground);
}
.clip-details[open] .clip-chevron {
    transform: rotate(180deg);
}
.clip-text {
    max-height: 240px;
    overflow-y: auto;
    font-size: 14px;
    line-height: 20px;
    overflow-wrap: anywhere;
    white-space: pre-line;
}
.clip-summary:focus-visible,
.clip-text:focus-visible {
    outline: 2px solid var(--ring);
    outline-offset: 2px;
}
@media (max-width: 699px) {
    .clips {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 16px 12px;
    }
    /* Открытый ролик занимает всю ширину, чтобы хватило места видео и кнопкам плеера. */
    .clip-active {
        grid-column: 1 / -1;
    }
    .clip-active .clip-art {
        width: min(100%, calc(70dvh * 9 / 16));
        margin-inline: auto;
    }
}
</style>
