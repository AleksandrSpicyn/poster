<script setup lang="ts">
import { dateLabel } from '@/lib/analytics';
import type { VersionView } from '@/lib/episodeView';
import { clock } from '@/lib/seriesStates';

defineProps<{ versions: VersionView[]; selectedId?: number }>();
const emit = defineEmits<{ select: [event: MouseEvent, hash: string] }>();

function details(version: VersionView) {
    return [version.date ? dateLabel(version.date) : '', version.durationMs ? clock(version.durationMs) : ''].filter(Boolean).join(', ');
}
</script>

<template>
    <nav class="versions" aria-label="Версии ролика">
        <a
            v-for="version in versions"
            :key="version.id"
            class="version"
            :href="'#version/' + version.id"
            :aria-current="version.id === selectedId ? 'true' : undefined"
            @click="emit('select', $event, '#version/' + version.id)"
        >
            <strong>{{ version.name }}</strong><span class="version-details">{{ details(version) }}</span>
        </a>
    </nav>
</template>

<style scoped>
.versions {
    display: grid;
    gap: 4px;
    margin-top: 12px;
}
.version {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
    min-height: 44px;
    padding: 11px 12px;
    border-radius: 8px;
    font-size: 14px;
    line-height: 22px;
}
.version:hover {
    background: var(--muted);
}
.version-details {
    color: var(--muted-foreground);
}
.version[aria-current='true'] {
    background: var(--accent);
    color: var(--accent-foreground);
}
.version[aria-current='true'] .version-details {
    color: inherit;
}
</style>
