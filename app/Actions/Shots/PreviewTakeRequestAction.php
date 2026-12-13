<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Enums\VideoProvider;
use App\Models\Prompt;
use App\Repositories\GenerationOperationRepository;
use App\Tasks\Shots\CompileShotPreview;
use Illuminate\Validation\ValidationException;

final readonly class PreviewTakeRequestAction
{
    public function __construct(private GenerationOperationRepository $operations, private CompileShotPreview $compiler) {}

    /** @return array<string, mixed> */
    public function run(Prompt $take): array
    {
        $operation = $this->operations->videoOperationForPreview($take);
        $payload = $operation?->result_snapshot['submission_payload'] ?? null;

        if (is_array($payload) && ! array_is_list($payload)) {
            /** @var array<string, mixed> $payload */
            return $payload;
        }
        $snapshot = $operation->request_snapshot ?? $take->input_snapshot ?? [];
        $provider = data_get($snapshot, 'video.provider');

        if (! is_string($provider) || VideoProvider::tryFrom($provider) === null || ! is_string(data_get($snapshot, 'video.model'))) {
            throw ValidationException::withMessages(['video' => 'Архив не содержит параметров для восстановления полного запроса.']);
        }

        return $this->compiler->run($snapshot);
    }
}
