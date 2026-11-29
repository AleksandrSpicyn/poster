<script setup lang="ts">
import ScreenplayDialog from './ScreenplayDialog.vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Link, usePage } from '@inertiajs/vue3';
import { useRoute } from '@/composables/useRoute';
import type { EpisodeWorkspaceProps, Screenplay } from '@/types/episodes';
import type { SharedData } from '@/types';
import type { CharacterRevision } from '@/types/series';
const model = defineModel<Screenplay>({ required: true });
const props = defineProps<{ characters: EpisodeWorkspaceProps['characters']; errors: Record<string, string | undefined>; disabled: boolean }>();
const page = usePage<SharedData & EpisodeWorkspaceProps>();
const route = useRoute();
function error(path: string) {
    return props.errors['script.' + path];
}
function toggleCharacter(character: CharacterRevision, event: Event) {
    const selected = (event.target as HTMLInputElement).checked;
    const versions = props.characters.filter((item) => item.character_id === character.character_id).map((item) => item.id);
    model.value.character_revision_ids = model.value.character_revision_ids.filter((id) => !versions.includes(id));
    if (selected) model.value.character_revision_ids.push(character.id);
}
</script>
<template>
    <div class="grid gap-3">
        <ScreenplayDialog title="Параметры эпизода"
            ><fieldset :disabled="disabled" class="grid gap-4">
                <label class="grid gap-1"
                    >Длительность этого эпизода, с
                    <input
                        type="number"
                        min="4"
                        max="300"
                        class="h-12 rounded border px-3"
                        placeholder="Из паспорта сериала"
                        :value="model.target_duration_seconds ?? ''"
                        @input="model.target_duration_seconds = ($event.target as HTMLInputElement).valueAsNumber || null"
                    />
                </label>
                <label class="grid gap-1"
                    >Постановочные заметки эпизода
                    <textarea v-model="model.scene_notes" rows="2" maxlength="4000" class="rounded border p-2" />
                </label>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="script-title">Название эпизода</Label
                        ><Input id="script-title" v-model="model.title" required maxlength="255" :aria-invalid="!!error('title')" /><InputError
                            :message="error('title')"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="script-objective">Цель эпизода</Label
                        ><Input
                            id="script-objective"
                            v-model="model.objective"
                            required
                            maxlength="5000"
                            :aria-invalid="!!error('objective')"
                        /><InputError :message="error('objective')" />
                    </div>
                </div>
                <div class="grid gap-2">
                    <Label for="script-caption">Подпись для Instagram и YouTube</Label>
                    <textarea id="script-caption" v-model="model.public_caption" rows="2" maxlength="1000" class="rounded-md border p-2" />
                    <InputError :message="error('public_caption')" />
                </div></fieldset></ScreenplayDialog
        ><ScreenplayDialog title="Персонажи и версии образов"
            ><fieldset :disabled="disabled" class="space-y-3">
                <legend class="px-2 text-sm font-semibold">Персонажи и версии образов</legend>
                <p class="text-muted-foreground text-xs">Выберите утверждённый образ для каждого персонажа эпизода.</p>
                <div v-for="character in characters" :key="character.id" class="flex min-h-11 flex-wrap items-center gap-3 text-sm">
                    <label class="flex cursor-pointer items-center gap-3"
                        ><input
                            type="checkbox"
                            :checked="model.character_revision_ids.includes(character.id)"
                            class="size-4"
                            @change="toggleCharacter(character, $event)"
                        /><span>{{ character.character_name ?? 'Персонаж' }} · версия образа {{ character.number }}</span></label
                    >
                    <Link
                        v-if="page.props.screenplay?.character_revision_ids.includes(character.id)"
                        class="text-primary underline"
                        :href="
                            route('characters.show', {
                                project: page.props.project.id,
                                series: page.props.series.id,
                                character: character.character_id,
                                episode: page.props.episode.id,
                            })
                        "
                        :aria-label="'Открыть персонажа ' + (character.character_name || '')"
                        >Открыть персонажа</Link
                    >
                </div>
                <p v-if="!characters.length" class="text-muted-foreground text-sm">
                    Сначала утвердите версию образа в библиотеке персонажей сериала.
                </p>
                <InputError :message="error('character_revision_ids')" /></fieldset
        ></ScreenplayDialog>
    </div>
</template>
