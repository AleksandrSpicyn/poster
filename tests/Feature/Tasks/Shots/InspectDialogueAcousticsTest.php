<?php

declare(strict_types=1);

use App\Tasks\Shots\InspectDialogueAcoustics;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

test('измеряет конец звуковой активности вместе с коротким хвостом', function (): void {
    $disk = Storage::fake('local');
    $path = $disk->path('take.mp4');
    $signal = 'aevalsrc=0.3*sin(2*PI*220*t)*between(t\,0.2\,0.65)+0.08*sin(2*PI*4300*t)*between(t\,0.7\,0.78):d=1.2:s=16000';
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', $signal, '-f', 'lavfi', '-i', 'color=s=16x16:d=1.2',
        '-c:a', 'aac', '-c:v', 'libx264', '-threads', '1', $path])->throw();

    $result = app(InspectDialogueAcoustics::class)->run($path, 1200, [['start_ms' => 100, 'end_ms' => 600]]);

    expect($result)->toHaveCount(1)
        ->and($result[0]['status'])->toBe('candidate')
        ->and($result[0]['candidate_end_ms'])->toBeGreaterThanOrEqual(780)->toBeLessThanOrEqual(800)
        ->and($result[0]['delta_ms'])->toBe($result[0]['candidate_end_ms'] - 600);
});

test('оставляет границу неопределённой при фоне или перекрытии', function (string $input, array $lines): void {
    $disk = Storage::fake('local');
    $path = $disk->path('take.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', $input, '-f', 'lavfi', '-i', 'color=s=16x16:d=1',
        '-c:a', 'aac', '-c:v', 'libx264', '-threads', '1', $path])->throw();

    $result = app(InspectDialogueAcoustics::class)->run($path, 1000, $lines);

    expect(array_column($result, 'status'))->each->toBe('inconclusive');
    expect(array_column($result, 'candidate_end_ms'))->each->toBeNull();
})->with([
    'постоянный шум' => ['anoisesrc=d=1:s=16000:seed=52', [['start_ms' => 100, 'end_ms' => 600]]],
    'тишина' => ['anullsrc=r=16000:cl=mono:d=1', [['start_ms' => 100, 'end_ms' => 600]]],
    'одиночный пик после тишины' => ['aevalsrc=0.3*sin(2*PI*220*t)*between(t\,0.6\,0.615):d=1:s=16000',
        [['start_ms' => 100, 'end_ms' => 650]]],
    'два одновременных голоса' => ['aevalsrc=0.3*sin(2*PI*220*t)*between(t\,0.2\,0.62):d=1:s=16000',
        [['start_ms' => 100, 'end_ms' => 580], ['start_ms' => 450, 'end_ms' => 600]]],
]);

test('обрабатывает отсутствующий звук и реплики без разметки', function (): void {
    $path = base_path('tests/Fixtures/shot.mp4');
    $inspector = app(InspectDialogueAcoustics::class);

    $missing = $inspector->run($path, 1000, [['start_ms' => 100, 'end_ms' => 600]]);
    $unplanned = $inspector->run($path, 1000, [['text' => 'Hello']]);

    expect($missing[0]['status'])->toBe('audio_unavailable')
        ->and($missing[0]['candidate_end_ms'])->toBeNull()
        ->and($unplanned)->toBe([]);
});

test('сохраняет смещение дорожки относительно начала видео', function (): void {
    $path = Storage::fake('local')->path('delayed.mp4');
    $signal = 'aevalsrc=0.25*sin(2*PI*280*t)*between(t\,0.1\,0.4):d=1:s=16000';
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'color=s=16x16:d=1.5', '-itsoffset', '0.35',
        '-f', 'lavfi', '-i', $signal, '-c:v', 'libx264', '-c:a', 'aac', '-threads', '1', $path])->throw();

    $result = app(InspectDialogueAcoustics::class)->run($path, 1500, [['start_ms' => 430, 'end_ms' => 700]]);

    expect($result[0]['status'])->toBe('candidate')
        ->and($result[0]['candidate_end_ms'])->toBeGreaterThanOrEqual(740)->toBeLessThanOrEqual(780);
});

test('сохраняет короткий хвост фразы до наступления тишины', function (string $tail, ?int $expected): void {
    $path = Storage::fake('local')->path('ending.mp4');
    $input = 'aevalsrc=0.3*sin(2*PI*220*t)*(between(t\,0.2\,0.5)+between(t\,'.$tail.')):d=1:s=16000';
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', $input, '-f', 'lavfi', '-i', 'color=s=16x16:d=1',
        '-c:a', 'aac', '-c:v', 'libx264', '-threads', '1', $path])
        ->throw();

    $result = app(InspectDialogueAcoustics::class)
        ->run($path, 1000, [['start_ms' => 100, 'end_ms' => 720]]);

    expect($result[0]['candidate_end_ms'])->toBe($expected);
})->with([
    'пауза внутри фразы' => ['0.6\,0.615', 620],
    'отдельный щелчок после фразы' => ['0.68\,0.695', null],
]);
