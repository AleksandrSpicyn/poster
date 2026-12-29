<script setup lang="ts">
import PublicationChannel from '@/components/series/PublicationChannel.vue';
import StatusBadge from '@/components/series/StatusBadge.vue';
import { platformNames } from '@/lib/analytics';
import { publicationState, publicationTime } from '@/lib/episodeView';
import type { PublicationSummary } from '@/types/episodes';
import { computed } from 'vue';

const props = defineProps<{ publications: PublicationSummary[]; hasVideo: boolean }>();
const rows = computed(() =>
    props.publications.map((publication) => ({ publication, status: publicationState(publication), time: publicationTime(publication) })),
);
function resultLabel(publication: PublicationSummary) {
    return 'Посмотреть результат, ' + [platformNames[publication.platform ?? ''], publication.channel_name].filter(Boolean).join(', ');
}
</script>

<template>
    <section id="release" class="block-section" aria-labelledby="posts">
        <header class="block-heading">
            <h2 id="posts" tabindex="-1">Публикации</h2>
            <p v-if="rows.length" class="note">Время указано по UTC</p>
        </header>
        <ul v-if="rows.length" class="posts">
            <li v-for="{ publication, status, time } in rows" :key="publication.id" class="post">
                <PublicationChannel :publication="publication" />
                <div class="post-status">
                    <StatusBadge :state="status.state" :label="status.label" />
                    <p v-if="status.note" class="note post-note">{{ status.note }}</p>
                </div>
                <time v-if="time" class="note post-time" :datetime="time.value">{{ time.label }}</time>
                <a
                    v-if="publication.status === 'published'"
                    class="text-link post-link"
                    :href="'#posts/' + publication.id"
                    :aria-label="resultLabel(publication)"
                    >Посмотреть результат</a
                >
            </li>
        </ul>
        <div v-else class="empty-box">
            <p>{{ hasVideo ? 'Ролик ещё не отправляли на площадки.' : 'Публикации появятся здесь, когда будет готов итоговый ролик.' }}</p>
        </div>
    </section>
</template>

<style scoped>
.posts {
    border-bottom: 1px solid var(--border);
}
.post {
    display: grid;
    grid-template-columns: minmax(170px, 1.1fr) minmax(0, 1.8fr) minmax(130px, 0.8fr) 210px;
    align-items: center;
    gap: 4px 24px;
    min-height: 76px;
    padding: 12px 0;
    border-top: 1px solid var(--border);
}
.post-status {
    grid-column: 2;
    min-width: 0;
}
.post-note {
    max-width: 56ch;
    margin-top: 2px;
    overflow-wrap: anywhere;
}
.post-time {
    grid-column: 3;
}
.post-link {
    grid-column: 4;
    justify-self: end;
}
@media (max-width: 1099px) {
    .post {
        grid-template-columns: minmax(150px, 1fr) minmax(0, 1.5fr) auto;
    }
    .post-time {
        grid-row: 2;
        grid-column: 2;
    }
    .post-link {
        grid-row: 1 / 3;
        grid-column: 3;
    }
}
@media (max-width: 699px) {
    .post {
        grid-template-columns: minmax(0, 1fr);
        gap: 6px;
        padding: 14px 0;
    }
    .post-status,
    .post-time,
    .post-link {
        grid-row: auto;
        grid-column: 1;
        justify-self: start;
    }
}
</style>
