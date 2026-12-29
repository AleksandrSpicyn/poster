<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\AssemblyStatus;
use App\Models\Episode;
use App\Models\EpisodeAssembly;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Episode */
class EpisodeSummaryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...($this->relationLoaded('currentRevision') ? $this->preview() : []),
            'id' => $this->id,
            'delivery_channel_ids' => $this->delivery_channel_ids,
            'series_id' => $this->series_id,
            'number' => $this->number,
            'title' => $this->title,
            'objective' => $this->objective,
            'validity' => $this->validity->value,
            'current_revision_id' => $this->current_revision_id,
            'accepted_assembly_id' => $this->accepted_assembly_id,
            'script_generation_status' => $this->script_generation_status?->value,
        ];
    }

    /** @return array<string, mixed> */
    private function preview(): array
    {
        $revision = $this->currentRevision;
        $shots = $ready = 0;
        $cover = $video = $duration = null;

        if ($revision !== null && $revision->episode_id === $this->id) {
            foreach ($revision->scenes as $scene) {
                $shots += $scene->shots->count();

                foreach ($scene->shots as $shot) {
                    $take = $shot->prompts->first();

                    if ($take !== null) {
                        $ready++;
                        $cover ??= $take->media->first();
                    }
                }
            }

            $assembly = $revision->assemblies->first(fn(EpisodeAssembly $item): bool => $item->id === $this->accepted_assembly_id)
                ?? $revision->assemblies->first(fn(EpisodeAssembly $item): bool => $item->status === AssemblyStatus::READY);
            $duration = $assembly?->duration_ms;
            $video = $assembly?->media->first() ?? $revision->assemblies->first(fn(EpisodeAssembly $item): bool => $item->media->isNotEmpty())?->media->first();
            $cover ??= $video;
        }

        return [
            'shots_count' => $shots,
            'ready_shots_count' => $ready,
            'duration_ms' => $duration,
            'has_video' => $video !== null,
            'cover' => $cover === null ? null : ['url' => route('episodes.media.preview', $cover->id), 'mime_type' => $cover->mime_type],
        ];
    }
}
