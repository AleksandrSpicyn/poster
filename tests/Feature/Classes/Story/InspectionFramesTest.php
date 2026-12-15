<?php

declare(strict_types=1);

use App\Classes\Story\InspectionFrames;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

test('отсчёт между сменами изображения показывает текущий кадр', function (): void {
    $disk = Storage::fake('local');
    $source = $disk->path('test.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=64x64:rate=2:duration=1',
        '-threads', '1', $source])->throw();

    $frames = InspectionFrames::sample($source, 1000, $disk->path(''), 3, 500, exactTimes: true);

    expect(array_keys($frames))->toBe([0, 450, 500, 900]);
    $images = array_map(static fn(int $index): string => file_get_contents($disk->path("frame-$index.jpg")) ?: throw new RuntimeException("Missing frame $index"), range(0, 3));
    expect($images[1])->toBe($images[0])
        ->and($images[2])->not->toBe($images[0])
        ->and($images[3])->toBe($images[2]);
});
