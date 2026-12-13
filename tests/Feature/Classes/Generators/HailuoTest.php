<?php

declare(strict_types=1);

use App\Classes\Generators\VideoGenerator\Hailuo\Hailuo;
use App\Data\VideoGenerationRequestData;
use App\Enums\VideoInputMode;
use App\Exceptions\VideoGeneratingException;
use App\Exceptions\VideoGenerationUncertainException;
use App\Settings\GeneralSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(/** @throws Exception */ function (): void {
    config([
        'services.hailuo.api_url' => 'https://api.minimax.io/v1',
        'services.hailuo.api_key' => 'test', 'services.hailuo.group_id' => 'group',
        'services.runway.api_key' => 'test', 'services.suno_unofficial.api_key' => 'test',
    ]);

    GeneralSettings::fake(['duration' => 10]);
});

test('Hailuo возвращает только готовое видео', /** @throws Exception */ function (array $response, ?string $expected): void {
    Http::fake([
        '*query/video_generation/*' => Http::response($response),
        '*files/retrieve*' => Http::response(['file' => ['download_url' => 'https://cdn.example.com/video.mp4']]),
    ]);

    expect(app(Hailuo::class)->check('video-1')?->videoUrl)->toBe($expected);
    Http::assertSent(fn(Request $request): bool => str_contains($request->url(), 'task_id=video-1'));
})->with([[[], null], [['file_id' => 'file-1'], 'https://cdn.example.com/video.mp4']]);

test('Hailuo не возвращает успех без URL готового файла', /** @throws Exception */ function (): void {
    Http::fake(['*query/video_generation/*' => Http::response(['file_id' => 'file-1']), '*files/retrieve*' => Http::response([])]);

    expect(fn() => app(Hailuo::class)->check('video-1'))->toThrow(VideoGeneratingException::class);
    Http::assertSentCount(2);
});

test('ошибка генератора не маскируется успешным результатом', /** @throws Exception */ function (): void {
    Http::fake(['https://api.minimax.io/v1/*' => Http::response(['message' => 'Unavailable'], 503)]);

    $client = app(Hailuo::class);

    expect(fn() => $client->generate(new VideoGenerationRequestData(prompt: 'idea', duration: 10, model: 'MiniMax-Hailuo-02', firstFrameUrl: 'image', resolution: '768P', aspectRatio: 'adaptive', returnLastFrame: false, generateAudio: false)))->toThrow(VideoGenerationUncertainException::class);
    Http::assertSentCount(1);
});

test('генератор отклоняет успешный HTTP с отсутствующим идентификатором', /** @throws Exception */ function (): void {
    config(['services.hailuo.api_key' => 'test', 'services.hailuo.group_id' => 'test', 'services.runway.api_key' => 'test', 'services.suno_unofficial.api_key' => 'test']);

    GeneralSettings::fake(['duration' => 10]);
    Http::fake(['https://api.minimax.io/v1/*' => Http::response([])]);

    $client = app(Hailuo::class);

    expect(fn() => $client->generate(new VideoGenerationRequestData(prompt: 'idea', duration: 10, model: 'MiniMax-Hailuo-02', firstFrameUrl: 'image', resolution: '768P', aspectRatio: 'adaptive', returnLastFrame: false, generateAudio: false)))->toThrow(VideoGenerationUncertainException::class);
    Http::assertSentCount(1);
});

test('Hailuo отклоняет неподдерживаемое продолжение до запроса', function (): void {
    Http::fake();
    $request = new VideoGenerationRequestData(prompt: 'Continue video', duration: 6, model: 'MiniMax-Hailuo-02', mode: VideoInputMode::EXTEND, sourceVideoUrl: 'previous.mp4', resolution: '768P', returnLastFrame: false, generateAudio: false);

    expect(fn() => app(Hailuo::class)->generate($request))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

test('закрепляет последний кадр только для поддерживаемого разрешения Hailuo', function (): void {
    Http::fake(['*video_generation*' => Http::response(['task_id' => 'both-frames'])]);
    $request = new VideoGenerationRequestData(
        prompt: 'Close the door',
        duration: 10,
        model: 'MiniMax-Hailuo-02',
        firstFrameUrl: 'first',
        lastFrameUrl: 'last',
        resolution: '512P',
        returnLastFrame: false,
        generateAudio: false,
    );
    $adapter = app(Hailuo::class);

    expect(fn() => $adapter->generate($request))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
    $request->resolution = '768P';

    expect($adapter->generate($request))->toBe('both-frames');
    Http::assertSent(fn(Request $sent): bool => $sent['first_frame_image'] === 'first' && $sent['last_frame_image'] === 'last' && $sent['duration'] === 10);
});
