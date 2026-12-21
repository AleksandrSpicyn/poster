<?php

declare(strict_types=1);

namespace App\Tasks\Publications;

use App\Classes\Media\ReadableMediaFile;
use App\Data\Publications\PreparedPublicationData;
use App\Data\PublishVideoData;
use App\Data\Tiktok\TiktokPublicationData;
use App\Enums\PublicationProviderPhase;
use App\Exceptions\PublicationRejectedException;
use App\Models\EpisodeAssembly;
use App\Models\Prompt;
use App\Models\PublicationRequest;
use App\Models\SeriesAssembly;
use App\Repositories\ChannelRepository;
use App\Repositories\EpisodeAssemblyRepository;
use App\Repositories\MediaRepository;
use App\Repositories\PromptRepository;
use App\Repositories\PublicationRequestRepository;
use App\Repositories\SeriesAssemblyRepository;
use Closure;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class PrepareEpisodePublication
{
    public function __construct(
        private readonly MediaRepository $media,
        private readonly PublicationRequestRepository $publications,
        private readonly EpisodeAssemblyRepository $assemblies,
        private readonly ChannelRepository $channels,
        private readonly PromptRepository $prompts,
        private readonly SeriesAssemblyRepository $finalAssemblies,
        private readonly ReadableMediaFile $files,
    ) {}

    /** @template T
     * @param Closure(PreparedPublicationData): T $consume
     * @return T
     */
    public function withPrepared(PublicationRequest $request, Closure $consume): mixed
    {
        $record = $this->publications->findOrFail($request->id);
        $assembly = $record->seriesAssembly ?? $record->assembly ?? $record->prompt;
        $media = null;

        if ($record->provider_phase !== PublicationProviderPhase::FINISH_REQUESTED && ($assembly instanceof EpisodeAssembly || $assembly instanceof SeriesAssembly || $assembly instanceof Prompt)) {
            $id = $record->payload['media_id'] ?? $assembly->getFirstMedia($assembly instanceof Prompt ? 'default' : $assembly::VIDEO)?->id;

            if (is_int($id) && $assembly->media()->whereKey($id)->where('disk', 's3')->exists()) {
                $media = $this->media->episodeExport($assembly, $id, $record->payload['sha256'] ?? null);

                if (! $media instanceof Media) {
                    throw new PublicationRejectedException('The remote publication file is not pinned to this assembly.');
                }
            }
        }

        if (! $media instanceof Media) {
            return $consume($this->prepare($record));
        }

        $checksum = $media->getCustomProperty('checksum');

        if (! is_string($checksum)) {
            throw new PublicationRejectedException('The remote publication file has no checksum.');
        }

        $prepared = false;

        try {
            return $this->files->withPath($media, function (string $path) use ($record, $checksum, $media, $consume, &$prepared): mixed {
                if (hash_file('sha256', $path) !== $checksum) {
                    throw new PublicationRejectedException('The accepted episode file no longer matches its checksum.');
                }

                $context = $this->prepare($record, $path, $media->id);
                $prepared = true;

                return $consume($context);
            });
        } catch (RuntimeException $exception) {
            if ($prepared || $exception instanceof PublicationRejectedException) {
                throw $exception;
            }

            throw new PublicationRejectedException('The accepted episode file could not be read before contacting the provider.');
        }
    }

    public function run(PublicationRequest $request): PreparedPublicationData
    {
        return $this->prepare($this->publications->findOrFail($request->id));
    }

    private function prepare(PublicationRequest $request, ?string $verifiedPath = null, ?int $verifiedId = null): PreparedPublicationData
    {
        if ($request->provider_phase === PublicationProviderPhase::FINISH_REQUESTED) {
            return new PreparedPublicationData($this->channels->forPublication($request), new PublishVideoData(
                '',
                '',
                $request->payload['title'],
                $request->payload['description'],
                $request->episode_assembly_id,
                $request->id,
            ), $request);
        }

        if (isset($request->payload['export_operation_id']) && ! isset($request->payload['media_id'], $request->payload['sha256'])) {
            throw new RuntimeException('Publication file has not been prepared.');
        }

        $options = isset($request->payload['tiktok']) ? TiktokPublicationData::from([...$request->payload['tiktok'], ...(isset($request->payload['media_id']) ? ['media_id' => $request->payload['media_id']] : [])]) : null;

        if ($request->prompt_id !== null) {
            $prompt = $this->prompts->forPublication($request);
            $media = isset($request->payload['media_id']) ? $this->media->episodeExport($prompt, $request->payload['media_id'], $request->payload['sha256'] ?? '') : $prompt->getFirstMedia();

            $path = $media?->disk === 's3' ? ($media->id === $verifiedId ? $verifiedPath : null) : $media?->getPath();

            if (! $media instanceof Media || ($options instanceof TiktokPublicationData && $options->media_id !== $media->id) || $path === null || ! is_file($path)) {
                throw new RuntimeException('The short video file is unavailable.');
            }

            $checksum = $media->disk === 's3' ? $media->getCustomProperty('checksum') : null;

            return new PreparedPublicationData($this->channels->forPublication($request), new PublishVideoData(
                $path,
                URL::temporarySignedRoute('prompts.export', now()->addHours(2), [
                    'prompt' => $prompt->id,
                    'media' => $media->id,
                    'owner' => $request->created_by,
                    ...(is_string($checksum) ? ['checksum' => $checksum] : []),
                ]),
                $request->payload['title'],
                $request->payload['description'],
                null,
                $request->id,
                short: $prompt,
                tiktok: $options,
            ), $request);
        }

        $final = $request->series_assembly_id !== null;
        $assembly = $final ? $this->finalAssemblies->withContext($request->series_assembly_id) : $this->assemblies->withMedia($request->episode_assembly_id ?? throw new RuntimeException('No source.'));
        $media = isset($request->payload['media_id'])
            ? $this->media->episodeExport($assembly, $request->payload['media_id'], $request->payload['sha256'] ?? '')
            : $assembly->getFirstMedia($final ? SeriesAssembly::VIDEO : EpisodeAssembly::VIDEO);

        $path = $media?->disk === 's3'
            ? ($media->id === $verifiedId ? $verifiedPath : null)
            : $media?->getPath();
        $checksum = $request->payload['sha256'] ?? ($media?->disk === 's3' ? $media->getCustomProperty('checksum') : null);

        if (! $media instanceof Media || ($options instanceof TiktokPublicationData && $options->media_id !== $media->id) || $path === null || ! is_file($path)) {
            throw new RuntimeException('The accepted episode file is unavailable.');
        }

        return new PreparedPublicationData($this->channels->forPublication($request), new PublishVideoData(
            $path,
            URL::temporarySignedRoute($final ? 'series_assemblies.export' : 'episodes.export', now()->addHours(2), [
                'assembly' => $assembly->id,
                ...(is_string($checksum) ? ['checksum' => $checksum] : []),
                'media' => $media->id,
                'owner' => $request->created_by,
            ]),
            $request->payload['title'],
            $request->payload['description'],
            $final ? null : $assembly->id,
            $request->id,
            $request->payload['made_for_kids'],
            $final ? $assembly->id : null,
            $request->payload['use_public_description'] ?? false,
            tiktok: $options,
            tags: $request->payload['tags'] ?? [],
        ), $request);
    }
}
