<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Story\Snapshot;
use App\Models\Shot;
use App\Repositories\DraftReceiptRepository;
use App\Repositories\MediaRepository;
use App\Tasks\Shots\AssertShotGenerationContext;
use Illuminate\Validation\ValidationException;

final readonly class InspectTakePreviewAction
{
    public function __construct(
        private AssertShotGenerationContext $guard,
        private PrepareShotGenerationInputSubAction $prepare,
        private DraftReceiptRepository $receipts,
        private MediaRepository $media,
        private PreviewVideoApprovalAction $preview,
    ) {}

    /** @return array{snapshot:array<string,mixed>,preview:array<string,mixed>,revision_id:int,episode_id:int,expected_version:int} */
    public function run(Shot $shot, int $project, int $series, int $asset): array
    {
        $shot = $this->guard->run($shot, allowDraftPreview: true);
        $revision = $shot->scene?->episodeRevision;
        $episode = $revision?->episode;
        $catalog = $episode?->series;
        $owner = $catalog?->project?->owner;

        if ($owner === null || $catalog->id !== $series || $catalog->project_id !== $project) {
            throw ValidationException::withMessages(['shot' => 'План недоступен.']);
        }

        $receipt = $this->receipts->frameForShot($owner->id, $project, $episode->id, $shot->id);

        if (($receipt['kind'] ?? null) !== 'video_prompt' || ($receipt['frame_media_id'] ?? null) !== $asset
            || ($receipt['series_id'] ?? null) !== $series || ($receipt['revision_id'] ?? null) !== $revision->id
            || ($receipt['expected_version'] ?? null) !== $episode->lock_version) {
            throw ValidationException::withMessages(['frame' => 'Кадр не закреплён за текущей версией видеопромпта.']);
        }

        $snapshot = $this->prepare->run($shot, $owner, null);
        $preview = $this->preview->inspect($catalog, $snapshot, $asset);

        if ($preview['frame_sha256'] !== ($receipt['frame_sha256'] ?? null)) {
            throw ValidationException::withMessages(['frame' => 'Выбранный кадр изменился.']);
        }

        // Authenticate pre-migration receipts against their original snapshot format.
        // This never grants approval or changes a stored snapshot.
        if ($preview['input_hash'] !== ($receipt['input_hash'] ?? null)) {
            $ids = $snapshot['pinned_media_ids'] ?? null;

            $mediaIds = is_array($ids) ? array_values(array_filter($ids, 'is_int')) : [];

            if ($mediaIds !== $ids) {
                throw ValidationException::withMessages(['video' => 'Не удалось сверить материалы дубля.']);
            }
            $legacy = $snapshot;
            $legacy['asset_rights'] = [];

            foreach ($this->media->byIds($mediaIds) as $material) {
                $legacy['asset_rights'][$material->id] = $material->getCustomProperty('rights', 'unknown');
            }
            unset($legacy['pinned_media_ids']);
            $snapshot = $legacy;
            $preview['input_hash'] = Snapshot::hash($legacy);
        }

        if ($preview['input_hash'] !== ($receipt['input_hash'] ?? null) || $preview['payload_hash'] !== ($receipt['payload_hash'] ?? null)) {
            throw ValidationException::withMessages(['video' => 'Параметры дубля изменились.']);
        }

        return ['snapshot' => $snapshot, 'preview' => $preview, 'revision_id' => $revision->id, 'episode_id' => $episode->id, 'expected_version' => $episode->lock_version];
    }
}
