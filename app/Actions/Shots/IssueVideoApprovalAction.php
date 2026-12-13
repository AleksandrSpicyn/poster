<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Billing\LooplingQuote;
use App\Classes\Story\Snapshot;
use App\Data\Shots\IssueVideoApprovalData;
use App\Enums\GenerationOperationStatus;
use App\Enums\VideoProvider;
use App\Models\GenerationOperation;
use App\Models\Prompt;
use App\Models\Series;
use App\Models\User;
use App\Repositories\GenerationOperationRepository;
use App\Tasks\Shots\ApproveOpeningFrame;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class IssueVideoApprovalAction
{
    public function __construct(private ApproveOpeningFrame $approve, private PreviewVideoApprovalAction $preview, private GenerationOperationRepository $operations) {}

    /** @return array<string, mixed> */
    public function run(Series $series, Prompt $take, GenerationOperation $operation, User $owner, IssueVideoApprovalData $data): array
    {
        return DB::transaction(function () use ($series, $take, $operation, $owner, $data): array {
            $preview = $this->preview->run($series, $take, $operation, $data->asset_id);

            if ($data->acknowledged_warnings_hash !== $preview['warnings_hash']) {
                throw ValidationException::withMessages(['warnings' => 'Подтвердите предупреждения для показанного запроса.']);
            }
            $operation = $this->approve->run($series, $take, $operation->id, $data->asset_id, deferSubmit: true);

            if (! $operation instanceof GenerationOperation) {
                throw ValidationException::withMessages(['operation' => 'Операция уже вышла из согласования.']);
            }

            $receipt = $operation->result_snapshot ?? [];
            $snapshot = $operation->request_snapshot;

            $payloadHash = $preview['payload_hash'];

            if ($payloadHash !== $data->payload_hash || ($receipt['approved_input_hash'] ?? null) !== $data->input_hash || ($receipt['approved_frame_sha256'] ?? null) !== $data->frame_sha256) {
                throw ValidationException::withMessages(['snapshot' => 'Обновите просмотр изменившегося запроса и кадра.']);
            }

            $video = $snapshot['video'] ?? null;
            $quote = $snapshot['loopling_quote'] ?? null;
            $inputMs = data_get($snapshot, 'animatic.duration_ms');

            if (! is_array($video) || ($video['provider'] ?? null) !== VideoProvider::LOOPLING->value
                || ! is_string($video['model'] ?? null) || ! is_string($video['resolution'] ?? null) || ! is_int($video['duration'] ?? null)
                || ($inputMs !== null && ! is_int($inputMs)) || ! is_array($quote)) {
                throw ValidationException::withMessages(['budget' => 'Нет подтверждаемой оценки стоимости этой видеогенерации.']);
            }

            try {
                $estimate = LooplingQuote::forClip($video['model'], $video['resolution'], $video['duration'], $inputMs);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['budget' => 'Тариф недоступен для сохранённых параметров.']);
            }

            if (Snapshot::hash($estimate) !== Snapshot::hash($quote) || $estimate['estimated_cents'] > $data->max_usd_cents) {
                throw ValidationException::withMessages(['budget' => 'Тариф изменился или стоимость превышает лимит.']);
            }

            $hash = Snapshot::hash(['operation' => $operation->id, 'input' => $data->input_hash, 'frame' => $data->frame_sha256, 'asset' => $data->asset_id, 'payload' => $payloadHash]);
            $grant = $receipt['submit_approval'] ?? null;

            if (! is_array($grant) || ($grant['hash'] ?? null) !== $hash || ($grant['max_usd_cents'] ?? null) !== $data->max_usd_cents
                || ($grant['expires_at'] ?? 0) <= now()->timestamp || isset($grant['consumed_at'])) {
                $grant = [
                    'id' => (string) Str::uuid(), 'hash' => $hash,
                    'warnings_hash' => $preview['warnings_hash'], 'payload_hash' => $payloadHash, 'approved_by' => $owner->id, 'max_usd_cents' => $data->max_usd_cents,
                    'estimated_usd_cents' => $estimate['estimated_cents'], 'expires_at' => now()->addMinutes(15)->timestamp,
                ];
            }

            $this->operations->update($operation, ['status' => GenerationOperationStatus::FRAME_REVIEW,
                'next_check_at' => null, 'error_code' => null, 'result_snapshot' => [...$receipt, 'submit_approval' => $grant]]);

            return [
                'id' => $grant['id'], 'hash' => $grant['hash'], 'max_usd_cents' => $grant['max_usd_cents'],
                'estimated_usd_cents' => $grant['estimated_usd_cents'], 'expires_at' => $grant['expires_at'],
            ];
        });
    }
}
