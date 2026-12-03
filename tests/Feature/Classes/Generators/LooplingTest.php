<?php

declare(strict_types=1);

use App\Classes\Billing\LooplingQuote;
use App\Classes\Generators\VideoGenerator\VideoGeneratorFactory;
use App\Data\VideoGenerationRequestData;
use App\Enums\VideoInputMode;
use App\Enums\VideoModel;
use App\Enums\VideoProvider;
use Illuminate\Support\Facades\Http;

test('считает стоимость дубля с необязательным аниматиком', function (VideoModel $model, ?int $ms, int $cents): void {
    $resolution = $model === VideoModel::LOOPLING_MAGI ? '1080p' : '480p';
    $quote = LooplingQuote::forClip($model->value, $resolution, 30, $ms);

    expect($quote['estimated_cents'])->toBe($cents);
})->with([
    [VideoModel::LOOPLING_FLASH, null, 174], [VideoModel::LOOPLING_FLASH, 5000, 178],
    [VideoModel::LOOPLING_FLASH, 15000, 178], [VideoModel::LOOPLING_FLASH, 30000, 213],
    [VideoModel::LOOPLING_MAGI, null, 207],
]);

test('отклоняет неподдерживаемые входы MAGI до отправки', function (bool $audio, bool $withVideo): void {
    $driver = app(VideoGeneratorFactory::class)->make(VideoProvider::LOOPLING);
    $request = new VideoGenerationRequestData(
        'Camera',
        10,
        'magi-2',
        VideoInputMode::REFERENCES,
        referenceImageUrls: ['https://poster.example/frame.png'],
        resolution: '1080p',
        aspectRatio: '9:16',
        returnLastFrame: false,
        generateAudio: $audio,
        referenceVideoUrls: $withVideo ? ['https://poster.example/motion.mp4'] : [],
    );

    expect(fn() => $driver->generate($request))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([[false, false], [true, true]]);
