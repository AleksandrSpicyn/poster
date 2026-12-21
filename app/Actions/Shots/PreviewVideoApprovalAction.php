<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Billing\LooplingQuote;
use App\Classes\Media\ReadableMediaFile;
use App\Classes\Story\Snapshot;
use App\Enums\AssetUsageRights;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Models\GenerationOperation;
use App\Models\Prompt;
use App\Models\Series;
use App\Tasks\Shots\CompileShotPreview;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class PreviewVideoApprovalAction
{
    public function __construct(private CompileShotPreview $compiler, private ReadableMediaFile $files) {}

    /** @return array{input_hash:string,frame_sha256:string,payload_hash:string,payload:array<string,mixed>,frame_media_id:int,estimate:?array{currency:string,rate_e4:int,input_ms:?int,output_seconds:int,billable_seconds:int,estimated_cents:int},warnings:array<string,mixed>,warnings_hash:?string,active_approval:?array{id:string,hash:string,expires_at:int,max_usd_cents:int},previous_expired:bool} */
    public function run(Series $series, Prompt $take, GenerationOperation $operation, ?int $assetId): array
    {
        if ($take->project_id !== $series->project_id || $operation->prompt_id !== $take->id
            || $operation->stage !== GenerationOperationStage::VIDEO || $operation->status !== GenerationOperationStatus::FRAME_REVIEW) {
            throw ValidationException::withMessages(['operation' => 'Операция недоступна для согласования.']);
        }

        $frame = $assetId === null ? $take->getFirstMedia(Prompt::SHOT_IMAGE) : $series->getMedia(Series::ASSETS)->firstWhere('id', $assetId);

        if ($frame === null || ! in_array($frame->disk, ['local', 's3'], true)
            || ! str_starts_with($frame->mime_type ?? '', 'image/') || AssetUsageRights::prohibitsUse($frame->getCustomProperty('rights'))) {
            throw ValidationException::withMessages(['frame' => 'Выбранный кадр недоступен.']);
        }

        try {
            $hash = $this->files->withPath($frame, fn(string $path): string|false => hash_file('sha256', $path), 5 * 1024 * 1024 - 1);
        } catch (RuntimeException) {
            $hash = false;
        }

        if ($hash === false) {
            throw ValidationException::withMessages(['frame' => 'Не удалось проверить кадр.']);
        }

        $payload = $this->compiler->run($operation->request_snapshot);

        $rights = $operation->request_snapshot['asset_rights'] ?? [];
        $warnings = array_filter([
            'missing_dialogue_delivery_lines' => $operation->request_snapshot['missing_dialogue_delivery_lines'] ?? [],
            'unverified_rights_ids' => is_array($rights) ? array_keys(array_filter($rights, static fn($right): bool => $right === 'unknown')) : [],
            'newer_character_revisions' => $operation->request_snapshot['newer_character_revisions'] ?? [],
            'frame_rights_unknown' => $assetId !== null && $frame->getCustomProperty('rights', 'unknown') === 'unknown',
        ]);

        $receipt = $operation->result_snapshot ?? [];
        $grant = $receipt['submit_approval'] ?? null;
        $bound = Snapshot::hash(['operation' => $operation->id, 'input' => Snapshot::hash($operation->request_snapshot),
            'frame' => $hash, 'asset' => $assetId, 'payload' => Snapshot::hash($payload)]);
        $expiresAt = is_array($grant) ? ($grant['expires_at'] ?? null) : null;
        $matches = is_array($grant) && ($grant['hash'] ?? null) === $bound && ! isset($grant['consumed_at'])
            && is_string($grant['id'] ?? null) && is_int($expiresAt) && is_int($grant['max_usd_cents'] ?? null);
        $active = $matches && $expiresAt > now()->timestamp;

        return ['active_approval' => $active ? ['id' => $grant['id'], 'hash' => $bound, 'expires_at' => $expiresAt, 'max_usd_cents' => $grant['max_usd_cents']] : null,
            'previous_expired' => $matches && ! $active, 'warnings' => $warnings, 'warnings_hash' => $warnings === [] ? null : Snapshot::hash($warnings), 'input_hash' => Snapshot::hash($operation->request_snapshot), 'frame_sha256' => $hash,
            'payload_hash' => Snapshot::hash($payload), 'payload' => $payload, 'frame_media_id' => $frame->id,
            'estimate' => LooplingQuote::withinSnapshot($operation->request_snapshot)];
    }
}
