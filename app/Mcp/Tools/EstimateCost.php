<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Shots\PrepareShotGenerationInputSubAction;
use App\Actions\Shots\PreviewVideoApprovalAction;
use App\Classes\Story\Snapshot;
use App\Models\GenerationOperation;
use App\Models\Shot;
use App\Repositories\DraftReceiptRepository;
use App\Repositories\GenerationOperationRepository;
use App\Repositories\MediaRepository;
use App\Tasks\Shots\AssertShotGenerationContext;
use App\Tasks\Shots\CompileShotPreview;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_estimate_cost')]
#[Description('Цена одного плана. Без идентификаторов предварительная оценка. С asset_id без operation_id проверяет закреплённый кадр актуального видеопромпта без записи. С operation_id проверяет первый кадр и промпт подготовленного дубля. Не выдаёт разрешения и не запускает генерацию.')]
#[IsReadOnly]
final class EstimateCost extends PreparedShotTool
{
    public function __construct(
        private readonly AssertShotGenerationContext $guard,
        private readonly PrepareShotGenerationInputSubAction $prepare,
        private readonly DraftReceiptRepository $receipts,
        private readonly MediaRepository $media,
        CompileShotPreview $compiler,
        private readonly GenerationOperationRepository $operations,
        private readonly PreviewVideoApprovalAction $preview,
    ) {
        parent::__construct($guard, $prepare, $compiler);
    }

    protected function read(Request $request, Shot $shot, int $project, int $series): Response|ResponseFactory
    {
        $id = $request->get('operation_id');
        $asset = $request->get('asset_id');

        if (! array_key_exists('operation_id', $request->all()) && ! array_key_exists('asset_id', $request->all())) {
            return parent::read($request, $shot, $project, $series);
        }

        if (! array_key_exists('operation_id', $request->all()) && is_int($asset) && $asset > 0
            && $request->get('source_prompt_id') === null && $request->get('animatic_id') === null) {
            return $this->draftPreview($shot, $project, $series, $asset);
        }

        if (! is_int($id) || $id < 1 || ($asset !== null && (! is_int($asset) || $asset < 1))
            || $request->get('source_prompt_id') !== null || $request->get('animatic_id') !== null) {
            return Response::error('invalid_arguments');
        }

        $job = $this->operations->forShotProject($id, $shot->id, $project);
        $take = $job?->prompt()->first();

        if (! $job instanceof GenerationOperation || $take === null || $take->shot_id !== $shot->id || $job->cancel_requested_at !== null) {
            return Response::error('operation_not_found');
        }

        try {
            $revision = $this->guard->run($shot)->scene?->episodeRevision;
            $owner = $revision?->episode?->series;
            $snapshot = $job->request_snapshot;

            if ($owner?->id !== $series || $owner->project_id !== $project || ($snapshot['series_id'] ?? null) !== $series
                || ($snapshot['episode_revision_id'] ?? null) !== $revision->id || $take->input_hash !== Snapshot::hash($snapshot)) {
                return Response::structured(['ready' => false, 'errors' => ['operation' => ['Параметры дубля изменились.']]]);
            }

            $preview = $this->preview->run($owner, $take, $job, $asset);
        } catch (ValidationException $exception) {
            return Response::structured(['ready' => false, 'errors' => $exception->errors()]);
        }

        return Response::structured([
            'ready' => true,
            'stage' => 'video',
            'pricing_status' => $preview['estimate'] === null ? 'unknown' : 'estimated',
            'quote' => $preview['estimate'],
            'video' => $snapshot['video'],
            'video_prompt' => $snapshot['video_prompt'],
            'operation_id' => $job->id,
            'prompt_id' => $take->id,
            'frame_media_id' => $preview['frame_media_id'],
            'frame_sha256' => $preview['frame_sha256'],
            'input_hash' => $preview['input_hash'],
            'payload_hash' => $preview['payload_hash'],
            'warnings' => (object) $preview['warnings'],
            'warnings_hash' => $preview['warnings_hash'],
        ]);
    }

    private function draftPreview(Shot $shot, int $project, int $series, int $asset): ResponseFactory
    {
        $base = ['mode' => 'take_preview', 'stage' => 'video', 'shot_id' => $shot->id];

        try {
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
                $preview['input_hash'] = Snapshot::hash($legacy);
            }

            if ($preview['input_hash'] !== ($receipt['input_hash'] ?? null) || $preview['payload_hash'] !== ($receipt['payload_hash'] ?? null)) {
                throw ValidationException::withMessages(['video' => 'Параметры дубля изменились.']);
            }

            return Response::structured([...$base, 'revision_id' => $revision->id, 'expected_version' => $episode->lock_version,
                'ready' => $preview['estimate'] !== null, 'pricing_status' => $preview['estimate'] === null ? 'unknown' : 'estimated',
                'quote' => $preview['estimate'], 'video' => $snapshot['video'], 'video_prompt' => $snapshot['video_prompt'],
                'frame_media_id' => $preview['frame_media_id'], 'frame_sha256' => $preview['frame_sha256'],
                'input_hash' => $preview['input_hash'], 'payload_hash' => $preview['payload_hash'],
                'warnings' => (object) $preview['warnings'], 'warnings_hash' => $preview['warnings_hash']]);
        } catch (ValidationException $exception) {
            return Response::structured([...$base, 'ready' => false, 'errors' => $exception->errors()]);
        }
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'operation_id' => $schema->integer()->min(1),
            'asset_id' => $schema->integer()->min(1)->description('Первый кадр из материалов сериала. Без него проверяется изображение самого дубля.'),
        ];
    }

    /** @param array<string, mixed> $snapshot */
    protected function prepared(Request $request, Shot $shot, int $project, array $snapshot): ResponseFactory
    {
        $quote = $snapshot['loopling_quote'] ?? null;
        $errors = $snapshot['preparation_errors'] ?? null;

        return Response::structured([
            'ready' => $errors === null,
            ...($errors === null ? [] : ['errors' => $errors]),
            'stage' => 'video',
            'pricing_status' => $quote === null ? 'unknown' : 'estimated',
            'quote' => $quote,
            'preparation_hash' => Snapshot::hash(['project_id' => $project, 'shot_id' => $shot->id, 'snapshot' => $snapshot]),
            'video' => $snapshot['video'],
        ]);
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'ready' => $schema->boolean()->required(),
            'errors' => $schema->object(),
            'stage' => $schema->string(),
            'mode' => $schema->string(),
            'shot_id' => $schema->integer(),
            'revision_id' => $schema->integer(),
            'expected_version' => $schema->integer(),
            'pricing_status' => $schema->string(),
            'quote' => $schema->object([
                'currency' => $schema->string()->required(),
                'rate_e4' => $schema->integer()->required(),
                'input_ms' => $schema->integer()->nullable()->required(),
                'output_seconds' => $schema->integer()->required(),
                'billable_seconds' => $schema->integer()->required(),
                'estimated_cents' => $schema->integer()->required(),
            ])->nullable(),
            'video' => $schema->object(),
            'preparation_hash' => $schema->string(),
            'video_prompt' => $schema->string(),
            'operation_id' => $schema->integer(),
            'prompt_id' => $schema->integer(),
            'frame_media_id' => $schema->integer(),
            'frame_sha256' => $schema->string(),
            'input_hash' => $schema->string(),
            'payload_hash' => $schema->string(),
            'warnings' => $schema->object(),
            'warnings_hash' => $schema->string()->nullable(),
        ];
    }
}
