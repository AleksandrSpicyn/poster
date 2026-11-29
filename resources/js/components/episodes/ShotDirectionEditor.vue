<script setup lang="ts">
import { computed, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import type { SharedData } from '@/types';
import type { EpisodeWorkspaceProps, ScreenplayShot } from '@/types/episodes';
import type { CharacterRevision } from '@/types/series';
import { Button } from '@/components/ui/button';
const shot = defineModel<ScreenplayShot>({ required: true });
const props = defineProps<{ speakers: (CharacterRevision & { character_name?: string })[] }>();
const page = usePage<SharedData & EpisodeWorkspaceProps>();
const references = computed(() => [
    ...(page.props.series.assets ?? [])
        .filter((asset) => asset.format === 'image')
        .map((asset) => ({ id: asset.id, url: asset.url, label: asset.label })),
    ...props.speakers.flatMap((person) =>
        (person.references ?? [])
            .filter(
                (image) =>
                    shot.value.direction?.visible_character_ids == null ||
                    shot.value.direction.visible_character_ids.includes(person.character_id) ||
                    shot.value.direction.reference_ids.includes(image.id),
            )
            .map((image) => ({ id: image.id, url: image.url, label: [person.character_name, image.label].filter(Boolean).join(' · ') })),
    ),
]);
const videoOnly = computed({
    get: () => shot.value.direction?.video_only_reference_ids ?? [],
    set: (ids: number[]) => {
        if (shot.value.direction) shot.value.direction.video_only_reference_ids = ids;
    },
});
watch(
    () => [shot.value.direction?.use_video_references, ...(shot.value.direction?.reference_ids ?? [])],
    () => {
        const direction = shot.value.direction;
        if (direction && videoOnly.value.length) {
            videoOnly.value = direction.use_video_references ? videoOnly.value.filter((id) => direction.reference_ids.includes(id)) : [];
        }
    },
);
</script>
<template>
    <div class="grid gap-3">
        <Button
            v-if="!shot.direction"
            type="button"
            variant="outline"
            @click="shot.direction = { visible_character_ids: null, reference_ids: [], cues: [], review_frame: true }"
            >Настроить кадр</Button
        >
        <div v-else class="grid gap-3 py-2">
            <label class="grid gap-2"
                >Первый кадр
                <textarea
                    v-model="shot.direction.opening_frame"
                    maxlength="3000"
                    class="block w-full rounded border p-2"
                    placeholder="Кто уже виден, где стоит камера и что находится в руках до начала действия"
                />
            </label>
            <label class="grid gap-2"
                >Постановка и звук <textarea v-model="shot.direction.notes" maxlength="3000" class="block w-full rounded border p-2" />
            </label>
            <label><input v-model="shot.direction.review_frame" type="checkbox" /> Согласовать первый кадр до генерации видео</label>
            <label
                ><input
                    type="checkbox"
                    :checked="shot.direction.visible_character_ids !== null"
                    @change="shot.direction.visible_character_ids = shot.direction.visible_character_ids === null ? [] : null"
                />
                Выбрать, кто виден в кадре</label
            >
            <div v-if="shot.direction.visible_character_ids !== null">
                <label v-for="person in speakers" :key="person.id" class="mr-3"
                    ><input v-model="shot.direction.visible_character_ids" type="checkbox" :value="person.character_id" />
                    {{ person.character_name }}</label
                >
            </div>
            <fieldset>
                <legend>Визуальные референсы</legend>
                <label class="block"
                    ><input v-model="shot.direction.use_video_references" type="checkbox" /> Передать выбранные изображения также в генерацию
                    видео</label
                >
                <div class="mt-3 grid gap-2 sm:grid-cols-2">
                    <label
                        v-for="image in references"
                        :key="image.id"
                        class="has-checked:border-primary flex min-w-0 items-center gap-2 rounded-lg border p-2"
                    >
                        <input
                            v-model="shot.direction.reference_ids"
                            type="checkbox"
                            :value="image.id"
                            :disabled="shot.direction.reference_ids.length >= 10 && !shot.direction.reference_ids.includes(image.id)"
                        />
                        <img :src="image.url" alt="" loading="lazy" class="size-12 rounded object-contain" />
                        <span class="min-w-0 text-sm wrap-anywhere">{{ image.label }}</span></label
                    >
                </div>
                <fieldset v-if="shot.direction.use_video_references && shot.direction.reference_ids.length" class="mt-3 grid gap-2">
                    <legend>Только в видео, после первого кадра</legend>
                    <label v-for="image in references.filter((item) => shot.direction?.reference_ids.includes(item.id))" :key="image.id">
                        <input v-model="videoOnly" type="checkbox" :value="image.id" /> {{ image.label }}
                    </label>
                </fieldset>
            </fieldset>
        </div>
    </div>
</template>
