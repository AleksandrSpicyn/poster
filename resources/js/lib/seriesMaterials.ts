import { assetKinds, type CharacterSummary, type SeriesAsset } from '@/types/series';

export const materialFormats = {
    image: { one: 'Изображение', many: 'Изображения' },
    video: { one: 'Видео', many: 'Видео' },
    audio: { one: 'Звук', many: 'Звук' },
    json: { one: 'Текст', many: 'Тексты' },
} as const;

export interface MaterialView {
    key: string;
    title: string;
    format: SeriesAsset['format'];
    formatLabel: string;
    url: string;
    extension: string;
    purpose?: string;
    durationMs?: number | null;
    createdAt?: string | null;
    character?: string;
}

export function assetMaterial(asset: SeriesAsset, characters: CharacterSummary[]): MaterialView {
    return {
        key: 'asset-' + asset.id,
        title: asset.label,
        format: asset.format,
        formatLabel: asset.format ? materialFormats[asset.format].one : 'Файл',
        url: asset.url,
        extension: asset.extension.toUpperCase(),
        purpose: assetKinds[asset.kind],
        durationMs: asset.duration_ms,
        createdAt: asset.created_at,
        character: asset.character_id ? characters.find((character) => character.id === asset.character_id)?.name : undefined,
    };
}

function extensionOf(fileName: string | null) {
    return fileName?.includes('.') ? (fileName.split('.').at(-1) ?? '').toUpperCase() : '';
}

/** Утверждённые ракурсы, голос и связанные с персонажем материалы сериала. */
export function characterMaterials(character: CharacterSummary, assets: SeriesAsset[]): MaterialView[] {
    const revision = character.current_revision;
    const references = (revision?.references ?? []).filter((reference) => reference.view !== 'voice');
    const voice = revision?.voice_sample;
    return [
        ...references.map((reference): MaterialView => ({
            key: 'reference-' + reference.id,
            title: reference.label,
            format: 'image',
            formatLabel: materialFormats.image.one,
            url: reference.url,
            extension: extensionOf(reference.file_name),
        })),
        ...(voice
            ? [
                  {
                      key: 'voice-' + voice.id,
                      title: 'Голос',
                      format: 'audio' as const,
                      formatLabel: materialFormats.audio.one,
                      url: voice.url,
                      extension: extensionOf(voice.file_name),
                  },
              ]
            : []),
        ...assets.filter((asset) => asset.character_id === character.id).map((asset) => assetMaterial(asset, [])),
    ];
}
