<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Billing\LooplingQuote;
use App\Classes\Generators\VideoGenerator\Seedance\ReferenceImage;
use App\Classes\Media\ReadableMediaFile;
use App\Classes\Story\Snapshot;
use App\Data\Series\SeriesAssetData;
use App\Enums\AssetUsageRights;
use App\Enums\SeriesAssetKind;
use App\Models\Series;
use App\Models\Shot;
use App\Models\User;
use App\Tasks\Series\StoreSeriesAsset;
use App\Tasks\Shots\AssertShotGenerationContext;
use App\Tasks\Shots\CompileShotPreview;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class SaveOpeningFrameDraftAction
{
    public function __construct(
        private AssertShotGenerationContext $context,
        private PrepareShotGenerationInputSubAction $prepare,
        private CompileShotPreview $compiler,
        private StoreSeriesAsset $assets,
        private ReadableMediaFile $files,
    ) {}

    /** @return array<string, mixed> */
    public function run(Shot $shot, Series $series, User $owner, string $base64, string $sha256): array
    {
        $bytes = base64_decode($base64, true);

        if ($bytes === false || strlen($bytes) >= 5 * 1024 * 1024 || hash('sha256', $bytes) !== $sha256) {
            throw ValidationException::withMessages(['frame' => 'invalid_image']);
        }

        $preview = $this->preview($shot, $series, $owner);

        $stream = tmpfile();

        if ($stream === false) {
            throw new RuntimeException('Could not allocate temporary storage.');
        }

        try {
            $path = stream_get_meta_data($stream)['uri'] ?? '';

            if (fwrite($stream, $bytes) !== strlen($bytes) || ! fflush($stream) || $path === '') {
                throw ValidationException::withMessages(['frame' => 'invalid_image']);
            }

            $file = new UploadedFile($path, 'frame', test: true);
            $mime = ReferenceImage::supportedMime($path);

            if ($mime === null || $file->getMimeType() !== $mime) {
                throw ValidationException::withMessages(['frame' => 'invalid_image']);
            }

            $asset = $this->assets->run($series, new SeriesAssetData('Первый кадр · план ' . $shot->id, SeriesAssetKind::INSERT, $file));

            if ($this->files->checksum($asset) !== $sha256) {
                throw ValidationException::withMessages(['frame' => 'checksum_mismatch']);
            }

            return ['frame_media_id' => $asset->id, 'frame_sha256' => $sha256, ...$preview];
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param array<string, mixed>|null $frame
     * @return array<string, mixed>
     */
    public function preview(Shot $shot, Series $series, User $owner, ?array $frame = null): array
    {
        $shot = $this->context->run($shot, allowDraftPreview: true);
        $binding = [];

        if ($frame !== null) {
            $asset = $series->getMedia(Series::ASSETS)->firstWhere('id', $frame['frame_media_id']);

            if ($asset === null || AssetUsageRights::prohibitsUse($asset->getCustomProperty('rights'))
                || $this->files->checksum($asset) !== $frame['frame_sha256']) {
                throw ValidationException::withMessages(['frame' => 'frame_changed']);
            }

            $binding = ['frame_media_id' => $asset->id, 'frame_sha256' => $frame['frame_sha256']];
        }

        try {
            $snapshot = $this->prepare->estimate($shot, $owner, null);
            $errors = $snapshot['preparation_errors'] ?? null;
            $quote = LooplingQuote::withinSnapshot($snapshot);
            $preview = [
                'pricing_status' => $quote === null ? 'unknown' : 'estimated', 'quote' => $quote,
                'video' => $snapshot['video'], 'input_hash' => Snapshot::hash($snapshot), ...($errors === null ? ['payload_hash' => Snapshot::hash($this->compiler->run($snapshot))] : ['errors' => $errors]),
            ];
        } catch (ValidationException $exception) {
            $preview = ['pricing_status' => 'unavailable', 'quote' => null, 'errors' => $exception->errors()];
        }

        return [...$binding, ...$preview];
    }
}
