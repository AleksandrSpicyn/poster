<script setup lang="ts">
import MaterialViewer from '@/components/series/MaterialViewer.vue';
import MediaArt from '@/components/series/MediaArt.vue';
import PageLinks from '@/components/series/PageLinks.vue';
import { useRoute } from '@/composables/useRoute';
import { getInitials } from '@/lib/getInitials';
import { characterMaterials } from '@/lib/seriesMaterials';
import type { PaginatedResource } from '@/types/content';
import type { CharacterSummary, SeriesSummary } from '@/types/series';
import { computed, ref } from 'vue';

const props = defineProps<{ projectId: number; series: SeriesSummary; characters: PaginatedResource<CharacterSummary> }>();
const route = useRoute();
const assets = computed(() => props.series.assets ?? []);
const people = computed(() =>
    props.characters.data.map((character) => {
        const items = characterMaterials(character, assets.value);
        const portrait = items.find((item) => item.format === 'image');
        return { character, items, portrait: portrait ? { url: portrait.url, mime_type: 'image/*' } : null };
    }),
);
const openedId = ref<number>();
const opened = computed(() => people.value.find((person) => person.character.id === openedId.value));
const openedCharacter = computed(() => {
    const character = opened.value?.character;
    if (!character) return undefined;
    return {
        name: character.name,
        role: character.story_role,
        about: character.current_revision?.description,
        href: route('characters.show', { project: props.projectId, series: props.series.id, character: character.id }),
    };
});
</script>

<template>
    <section class="block-section" aria-labelledby="characters">
        <header class="block-heading"><h2 id="characters" tabindex="-1">Персонажи</h2></header>
        <ul v-if="people.length" class="people">
            <li v-for="{ character, portrait } in people" :key="character.id">
                <button class="tile" type="button" aria-haspopup="dialog" @click="openedId = character.id">
                    <MediaArt class="portrait" :media="portrait" :blank="getInitials(character.name)" />
                    <strong class="tile-title">{{ character.name }}</strong>
                    <span v-if="character.story_role" class="note role">{{ character.story_role }}</span>
                </button>
            </li>
        </ul>
        <div v-else class="empty-box"><p>Персонажи появятся здесь, когда для них будут готовы образы.</p></div>
        <PageLinks label="Страницы персонажей" :page="characters" />
        <MaterialViewer v-if="opened" :key="opened.character.id" :items="opened.items" :character="openedCharacter" @close="openedId = undefined" />
    </section>
</template>

<style scoped>
.people {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
    gap: 24px 16px;
}
.portrait {
    aspect-ratio: 4 / 5;
    border-radius: 12px;
}
.role {
    margin-top: 2px;
    overflow-wrap: anywhere;
}
@media (max-width: 699px) {
    .people {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 20px 12px;
    }
}
</style>
