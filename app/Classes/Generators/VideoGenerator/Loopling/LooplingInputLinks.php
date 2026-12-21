<?php

declare(strict_types=1);

namespace App\Classes\Generators\VideoGenerator\Loopling;

use App\Classes\Story\Snapshot;
use App\Models\GenerationOperation;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** @phpstan-type InputPin array{media_id:int,model_type:string,model_id:int,rights:mixed,sha256:string,excerpt_ms:?int,result_sha256:?string} */
final class LooplingInputLinks
{
    /** @var array<string, InputPin> */
    private array $pins = [];

    public function __construct(private readonly GenerationOperation $operation) {}

    /** @return array<string, InputPin> */
    public function pins(): array
    {
        return $this->pins;
    }

    public function url(Media $media, string $sha256, ?string $localPath = null, ?int $excerptMs = null, ?string $excerptHash = null): string
    {
        $expires = ($this->operation->started_at ?? now())->copy()->addHours(6);

        if ($expires->isPast()) {
            throw new RuntimeException('Истёк срок выдачи материалов для первоначальной попытки Loopling.');
        }

        if ($media->disk === 'local') {
            return Storage::disk('loopling-inputs')->temporaryUrl($localPath ?? $media->getPathRelativeToRoot(), $expires);
        }

        if ($media->disk !== 's3' || $this->operation->started_at === null) {
            throw new RuntimeException('The private Loopling input has no stable delivery scope.');
        }

        $pin = [
            'media_id' => $media->id,
            'model_type' => $media->model_type,
            'model_id' => (int) $media->model_id,
            'rights' => $media->getCustomProperty('rights', 'unknown'),
            'sha256' => $sha256,
            'excerpt_ms' => $excerptMs,
            'result_sha256' => $excerptHash,
        ];
        $binding = Snapshot::hash($pin);
        $this->pins[$binding] = $pin;

        return URL::temporarySignedRoute('loopling.generation-input', $expires, [
            'operation' => $this->operation->id,
            'binding' => $binding,
        ]);
    }
}
