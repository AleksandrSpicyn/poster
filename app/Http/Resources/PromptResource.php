<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\GenerationOperation;
use App\Models\Prompt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Проекция генерации для списка Inertia; ожидает project и media из GetPromptsList.
 * URL ведёт на итоговое медиа, а не на исходный video_url провайдера.
 *
 * @mixin Prompt
 */
class PromptResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        if ($this->shot_id !== null) {
            $shot = $this->shot;
            $revision = $shot?->scene?->episodeRevision;
            $episode = $revision?->episode;
            $series = $episode?->series;
            abort_if($shot === null || $revision === null || $episode === null || $series === null || $series->project_id !== $this->project_id, 404);

            $url = route('episodes.revisions.show', ['series' => $series->id, 'episode' => $episode->id, 'revision' => $revision->id]);
            $media = $this->media->whereIn('disk', ['local', 's3'])->unique('collection_name')->keyBy('collection_name');

            return [
                'id' => $this->id,
                'project' => $this->project?->name,
                'series_name' => $series->name,
                'episode_number' => $episode->number,
                'shot_id' => $shot->id,
                'take_number' => $this->take_number,
                'title' => $shot->title ?: $shot->action,
                'shot_url' => $url . '#shots/' . $shot->id . ($this->take_number === null ? '' : '/take/' . $this->take_number),
                'url' => isset($media[Prompt::SHOT_VIDEO]) ? route('episodes.media.preview', $media[Prompt::SHOT_VIDEO]->id) : '',
                'image_url' => isset($media[Prompt::SHOT_IMAGE]) ? route('episodes.media.preview', $media[Prompt::SHOT_IMAGE]->id) : '',
                'generated' => $this->generated,
                'operations' => $this->generationOperations->map(static fn(GenerationOperation $operation): array => [
                    'stage' => $operation->stage->value,
                    'status' => $operation->status->value,
                    'status_label' => $operation->status->label(),
                ])->all(),
                'created_at' => $this->created_at?->toFormattedDateString(),
            ];
        }

        $media = $this->generated ? $this->getFirstMedia() : null;
        $stage = $this->stage();

        return [
            'id' => $this->id,
            'title' => $this->prompt,
            'url' => $media instanceof Media ? route('prompts.media', ['prompt' => $this->id, 'media' => $media->id]) : '',
            'project' => $this->project?->name,
            'generated' => $this->generated,
            'stage' => $stage->value,
            'stage_label' => $stage->label(),
            'created_at' => $this->created_at?->toFormattedDateString(),
        ];
    }
}
