<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import ShotRequestJson from './ShotRequestJson.vue';
import { computed, ref, watch } from 'vue';

const delivery = defineModel<string | null>();
const props = defineProps<{ id: string; speaker: string; text: string; error?: string }>();
const presets = [
    { label: 'Устало', cue: 'Quiet, on a tired exhale. Let the pitch fall on the final word.' },
    { label: 'Спокойно', cue: 'Even pace, steady volume and a relaxed ending.' },
    { label: 'Настороженно', cue: 'Lower the voice and leave a short pause before the final word.' },
    { label: 'Игриво', cue: 'Speak lightly, with a brief lift in pitch on the stressed word.' },
    { label: 'Сдерживая гнев', cue: 'Use clipped syllables and a firm, controlled ending.' },
];
const preset = ref('');
const checked = ref(false);
const preview = computed(() => ({ character: props.speaker, text: props.text, delivery: delivery.value?.trim() || null }));

watch(preview, () => {
    checked.value = false;
    if (preset.value !== delivery.value) preset.value = '';
});
function applyPreset() {
    if (preset.value) delivery.value = preset.value;
}
const feedback = computed(() => {
    if (!props.text.trim()) return 'Введите текст реплики.';
    if (!preview.value.delivery) return 'Для этой реплики не указана подача. Можно выбрать шаблон или добавить ремарку.';
    return 'Подача задана.';
});
</script>

<template>
    <div class="grid min-w-0 gap-3">
        <div class="grid gap-2">
            <Label :for="id + '-preset'">Шаблон интонации</Label>
            <select :id="id + '-preset'" v-model="preset" class="list-select w-full" @change="applyPreset">
                <option value="">Своя подача</option>
                <option v-for="item in presets" :key="item.label" :value="item.cue">{{ item.label }}</option>
            </select>
        </div>
        <div class="grid gap-2">
            <Label :for="id + '-delivery'">Как произнести</Label>
            <textarea
                :id="id + '-delivery'"
                v-model="delivery"
                rows="3"
                maxlength="300"
                class="studio-field focus-visible:ring-ring/50 w-full resize-y focus-visible:ring-2"
                :aria-describedby="id + '-delivery-help'"
                placeholder="Например, тихо, на выдохе, с ударением на последнем слове"
            />
            <p :id="id + '-delivery-help'" class="text-muted-foreground text-xs">
                Шаблон заполняет ремарку. Её можно отредактировать для этой реплики.
            </p>
            <InputError :message="error" />
        </div>
        <details>
            <summary class="cursor-pointer text-sm">Предпросмотр для модели</summary>
            <ShotRequestJson :payload="preview" label="Текст и подача реплики" />
        </details>
        <Button type="button" variant="secondary" class="h-11 justify-self-start" @click="checked = true">Проверить реплику</Button>
        <p role="status" class="text-sm" :class="{ 'text-amber-700 dark:text-amber-300': !preview.delivery }">{{ checked ? feedback : '' }}</p>
    </div>
</template>
