<?php

declare(strict_types=1);

use App\Classes\Billing\LooplingQuote;
use App\Classes\Generators\VideoGenerator\Loopling\Loopling;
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
    [VideoModel::LOOPLING_FLASH, null, 170], [VideoModel::LOOPLING_FLASH, 5000, 174],
    [VideoModel::LOOPLING_FLASH, 15000, 174], [VideoModel::LOOPLING_FLASH, 30000, 209],
    [VideoModel::LOOPLING_MAGI, null, 185],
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

test('сверяет новый ответ каталога перед каждой отправкой', function (): void {
    $catalog = ['id' => 'seedance-2.5-flash', 'available' => true, 'availability' => ['resolutions' => ['480p' => true]]];
    Http::fake(['loopling.ai/v1/models/seedance-2.5-flash' => Http::sequence()
        ->push([...$catalog, 'pricing' => ['usd_payg_per_second' => ['480p' => 0.07]]])
        ->push([...$catalog, 'pricing' => ['usd_payg_per_second' => ['480p' => 0.05]]])
        ->push([...$catalog, 'pricing' => ['usd_payg_per_second' => ['480p' => 0.06]]])]);
    $request = new VideoGenerationRequestData('Camera', 5, 'seedance-2.5-flash');
    $driver = app(Loopling::class);

    expect(fn() => $driver->verifyRate($request, 564))->toThrow(RuntimeException::class);
    $driver->verifyRate($request, 564);
    expect(fn() => $driver->verifyRate($request, 564))->toThrow(RuntimeException::class);
    Http::assertSentCount(3);
});

test('собирает дубль HappyWan из стартового кадра и двух портретов', function (): void {
    $snapshot = ['video' => ['model' => 'happywan', 'resolution' => '480p', 'duration' => 9, 'aspect_ratio' => '9:16', 'generate_audio' => true], 'video_prompt' => 'Jump through the hoop.'];
    $opening = 'https://poster.example/opening.png';
    $portraits = ['https://poster.example/kitten.png', 'https://poster.example/raccoon.png'];
    $request = VideoGenerationRequestData::forShot($snapshot, $opening, $portraits, [], []);

    $payload = app(Loopling::class)->payload($request);

    expect($payload)->toBe([
        'model' => 'happywan', 'prompt' => 'Jump through the hoop.', 'duration' => 9,
        'aspect_ratio' => '9:16', 'resolution' => '480p', 'generate_audio' => true,
        'reference_image_urls' => [$opening, ...$portraits],
    ]);
});

test('считает HappyWan по секундам результата и входного видео', function (?int $inputMs, int $cents): void {
    $quote = LooplingQuote::forClip('happywan', '480p', 9, $inputMs);

    expect($quote['estimated_cents'])->toBe($cents);
})->with([[null, 35], [2000, 43]]);
