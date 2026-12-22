<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Actions\Shots\SubmitDevelopmentVideoAction;
use App\Classes\Generators\VideoGenerator\Seedance\InputRejection;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Enums\VideoProvider;
use App\Models\GenerationOperation;
use App\Models\Series;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin GenerationOperation */
class GenerationOperationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $looplingVideo = $this->stage === GenerationOperationStage::VIDEO && data_get($this->request_snapshot, 'video.provider') === VideoProvider::LOOPLING->value;
        $requiresBudgetApproval = $looplingVideo;
        $series = $request->route('series');
        $owner = $request->user();

        if ($requiresBudgetApproval && $this->status === GenerationOperationStatus::FRAME_REVIEW && $this->production_run_id === null
            && $series instanceof Series && $owner instanceof User) {
            $requiresBudgetApproval = ! app(SubmitDevelopmentVideoAction::class)->allows($series->project_id, $series->id, $owner->id);
        }

        return [
            'id' => $this->id,
            'stage' => $this->stage->value,
            'stage_label' => $this->stage->label(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'can_retry_download' => $this->stage === GenerationOperationStage::DOWNLOAD
                && in_array($this->status, [GenerationOperationStatus::FAILED, GenerationOperationStatus::CANCELLED], true)
                && is_string($this->result_snapshot['video_url'] ?? null),
            'retrying_download' => $this->stage === GenerationOperationStage::DOWNLOAD
                && in_array($this->status, [GenerationOperationStatus::PLANNED, GenerationOperationStatus::RUNNING], true)
                && isset($this->result_snapshot['retry_requested_at']),
            'loopling_video' => $looplingVideo,
            'budget_approval' => $requiresBudgetApproval,
            'approval_used' => data_get($this->result_snapshot, 'submit_approval.consumed_at') !== null,
            'approved_frame_media_id' => isset($this->result_snapshot['frame_approved_at']) ? ($this->result_snapshot['approved_frame_id'] ?? $this->result_snapshot['image_media_id'] ?? null) : null,
            'rejected_inputs' => $this->stage === GenerationOperationStage::VIDEO && $this->error_code !== null
                && ($this->provider->value ?? data_get($this->request_snapshot, 'video.provider')) === VideoProvider::SEEDANCE->value
                ? InputRejection::labels($this->error_code, $this->request_snapshot, $this->result_snapshot ?? []) : [],
            'error_code' => $this->error_code,
            'provider' => $this->provider?->value,
            'model' => $this->model,
            'check_count' => $this->check_count,
            'cancel_requested_at' => $this->cancel_requested_at?->toISOString(),
        ];
    }
}
