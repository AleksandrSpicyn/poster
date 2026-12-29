<script setup lang="ts">
import { isRecord } from '@/lib/isRecord';
import { computed, ref, watch } from 'vue';

const props = defineProps<{ url: string; label: string }>();
const source = ref<string>();
const failed = ref(false);

watch(
    () => props.url,
    async (url, _previous, onCleanup) => {
        const controller = new AbortController();
        onCleanup(() => controller.abort());
        source.value = undefined;
        failed.value = false;
        try {
            const response = await fetch(url, { signal: controller.signal });
            if (!response.ok) throw new Error('Material is unavailable.');
            const text = await response.text();
            if (!controller.signal.aborted) source.value = text;
        } catch {
            if (!controller.signal.aborted) failed.value = true;
        }
    },
    { immediate: typeof window !== 'undefined' },
);

/** Сценарий сезона показывается списком серий, остальные тексты без изменений. */
const season = computed(() => {
    if (!source.value) return null;
    try {
        const plan: unknown = JSON.parse(source.value);
        if (!isRecord(plan) || !Array.isArray(plan.episodes)) return null;
        return {
            title: typeof plan.title === 'string' ? plan.title : '',
            episodes: plan.episodes.map((episode: unknown, index) => ({
                title: isRecord(episode) && typeof episode.title === 'string' ? episode.title : 'Серия ' + (index + 1),
                objective: isRecord(episode) && typeof episode.objective === 'string' ? episode.objective : '',
            })),
        };
    } catch {
        return null;
    }
});
</script>

<template>
    <div class="reading" tabindex="0" role="region" :aria-label="label">
        <p v-if="failed" role="alert">Не удалось открыть текст.</p>
        <p v-else-if="source === undefined" role="status">Загрузка текста</p>
        <template v-else-if="season">
            <h3 v-if="season.title" class="season-title">{{ season.title }}</h3>
            <ol class="season">
                <li v-for="(episode, index) in season.episodes" :key="index">
                    <strong>{{ episode.title }}</strong>
                    <span v-if="episode.objective" class="note">{{ episode.objective }}</span>
                </li>
            </ol>
            <details class="source">
                <summary class="source-summary">Полный текст</summary>
                <pre class="plain">{{ source }}</pre>
            </details>
        </template>
        <pre v-else class="plain">{{ source }}</pre>
    </div>
</template>

<style scoped>
.reading {
    align-self: start;
    overflow: auto;
    width: 100%;
    max-height: 66dvh;
    padding: 28px 32px;
    border: 1px solid var(--border);
    border-radius: 10px;
    background: var(--card);
}
.season-title {
    margin-bottom: 12px;
    font-weight: 700;
}
.season {
    display: grid;
    gap: 12px;
    padding-left: 24px;
    list-style: decimal;
}
.source {
    margin-top: 16px;
}
.source-summary {
    min-height: 44px;
    padding-block: 10px;
    cursor: pointer;
}
.plain {
    font: inherit;
    overflow-wrap: anywhere;
    white-space: pre-wrap;
}
@media (max-width: 699px) {
    .reading {
        max-height: 56dvh;
        padding: 18px;
    }
}
</style>
