<script setup lang="ts">
import MaterialViewer from '@/components/series/MaterialViewer.vue';
import MediaArt from '@/components/series/MediaArt.vue';
import SoundWave from '@/components/series/SoundWave.vue';
import { assetMaterial, materialFormats, type MaterialView } from '@/lib/seriesMaterials';
import { clock } from '@/lib/seriesStates';
import type { CharacterSummary, SeriesAsset } from '@/types/series';
import { File, FileText, Image as ImageIcon, Music, Video } from '@lucide/vue';
import { computed, ref } from 'vue';

const props = defineProps<{ assets: SeriesAsset[]; characters: CharacterSummary[] }>();
type Format = keyof typeof materialFormats;
const icons = { image: ImageIcon, video: Video, audio: Music, json: FileText };
const formats: Format[] = ['image', 'video', 'audio', 'json'];
const materials = computed(() => props.assets.map((asset) => assetMaterial(asset, props.characters)));
const available = computed(() => formats.filter((format) => materials.value.some((material) => material.format === format)));
const filter = ref<Format>();
const visible = computed(() =>
    filter.value && available.value.includes(filter.value) ? materials.value.filter((material) => material.format === filter.value) : materials.value,
);
const openedKey = ref<string>();

function preview(material: MaterialView) {
    if (material.format !== 'image' && material.format !== 'video') return null;
    return { url: material.url, mime_type: material.format + '/*' };
}
</script>

<template>
    <section class="block-section" aria-labelledby="materials">
        <header class="block-heading"><h2 id="materials" tabindex="-1">Материалы</h2></header>
        <template v-if="materials.length">
            <div v-if="available.length > 1" class="choices filters" role="group" aria-label="Тип материалов">
                <button class="choice" type="button" :aria-pressed="!filter" @click="filter = undefined">Все</button>
                <button
                    v-for="format in available"
                    :key="format"
                    class="choice"
                    type="button"
                    :aria-pressed="filter === format"
                    @click="filter = format"
                >
                    {{ materialFormats[format].many }}
                </button>
            </div>
            <ul class="materials">
                <li v-for="material in visible" :key="material.key">
                    <button class="tile" type="button" aria-haspopup="dialog" @click="openedKey = material.key">
                        <MediaArt class="material-art" :media="preview(material)">
                            <SoundWave v-if="material.format === 'audio'" :bars="20" />
                            <span v-if="material.format === 'json'" class="sheet" aria-hidden="true">{{ material.title }}</span>
                            <span class="format">
                                <component :is="material.format ? icons[material.format] : File" class="size-3.5" aria-hidden="true" />
                                {{ material.formatLabel }}
                            </span>
                            <span v-if="material.durationMs" class="art-time">{{ clock(material.durationMs) }}</span>
                        </MediaArt>
                        <strong class="tile-title">{{ material.title }}</strong>
                        <span v-if="material.character || material.purpose" class="note purpose">{{ material.character ?? material.purpose }}</span>
                    </button>
                </li>
            </ul>
        </template>
        <div v-else class="empty-box"><p>Изображения, видео, звук и тексты сериала появятся здесь.</p></div>
        <MaterialViewer v-if="openedKey" :items="visible" :start-key="openedKey" @close="openedKey = undefined" />
    </section>
</template>

<style scoped>
.filters {
    margin-bottom: 20px;
}
.materials {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(210px, 1fr));
    gap: 24px 16px;
}
.material-art {
    aspect-ratio: 4 / 3;
    border-radius: 10px;
}
.format {
    position: absolute;
    bottom: 6px;
    left: 6px;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 3px 8px;
    border-radius: 6px;
    background: rgb(17 19 20 / 82%);
    color: #f6f4ed;
    font-size: 12px;
    line-height: 18px;
}
.sheet {
    position: absolute;
    inset: 14% 16% 0 26%;
    overflow: hidden;
    padding: 12px 14px;
    border-radius: 6px 6px 0 0;
    background: #fdfcf7;
    color: #20251e;
    font-size: 12px;
    line-height: 16px;
    overflow-wrap: anywhere;
}
.purpose {
    margin-top: 2px;
}
@media (max-width: 699px) {
    .materials {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 20px 12px;
    }
}
</style>
