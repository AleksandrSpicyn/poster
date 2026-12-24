<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

test('архив связывает смену кадра с речью и отделяет наблюдения от пропусков', function (): void {
    $disk = Storage::fake('local');
    $path = $disk->path('take.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'color=black:s=32x32:r=25:d=1.2', '-f', 'lavfi', '-i', 'color=white:s=32x32:r=25:d=1.2',
        '-f', 'lavfi', '-i', 'anullsrc=d=2.4', '-filter_complex', '[0:v][1:v]concat=n=2:v=1:a=0[v]', '-map', '[v]', '-map', '2:a', '-threads', '1', $path])
        ->throw();
    $disk->put('inspection.json', json_encode(['result' => [
        'media_sha256' => hash_file('sha256', $path), 'duration_ms' => 2400,
        'shot_transitions' => ['continuous_take' => true],
        'identity_reference_ids' => [41], 'findings' => [['kind' => 'identity'], ['kind' => 'motion'], ['kind' => 'articulation']],
        'action_order' => ['status' => 'response_before_prerequisite'],
        'dialogue_timing' => [
            ['line' => 1, 'status' => 'outside_window', 'planned_start_ms' => 0, 'planned_end_ms' => 700, 'observed_start_ms' => 800, 'observed_end_ms' => 1400],
            ['line' => 2, 'status' => 'inconclusive', 'planned_start_ms' => 1700, 'planned_end_ms' => 2200],
        ], 'dialogue_repetitions' => [['after_line' => 1]],
    ]], JSON_THROW_ON_ERROR));

    $status = Artisan::call('quality:archive', ['videos' => [$path, base_path('tests/Fixtures/shot.mp4')], '--inspection' => [$disk->path('inspection.json')]]);
    $rows = explode("\n", trim(Artisan::output()));

    expect($status)->toBe(0)
        ->and($rows)->toHaveCount(2);
    $report = json_decode($rows[0], true, flags: JSON_THROW_ON_ERROR);
    $other = json_decode($rows[1], true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($report, 'metrics.changes_ms'))->toBe([1200])
        ->and(data_get($report, 'metrics.still_intervals.0.start_ms'))->toBe(0)
        ->and(data_get($report, 'metrics.has_audio'))->toBeTrue()
        ->and(data_get($report, 'quality.editing.during_speech'))->toBe([['line' => 1, 'frame_ms' => 1200]])
        ->and(data_get($report, 'quality.editing.continuous_take_conflict'))->toBeTrue()
        ->and(data_get($report, 'quality.repair_suggestions.1'))->toBe(['method' => 'check_transition', 'reason' => 'continuous_take', 'frame_ms' => 1200])
        ->and(data_get($other, 'quality.repair_suggestions'))->toBe([])
        ->and(data_get($report, 'quality.staging.still_during_speech.0'))->toBe(['line' => 1, 'start_ms' => 800, 'end_ms' => 1200])
        ->and(data_get($report, 'quality.staging.finding_indexes'))->toBe([1])
        ->and(data_get($report, 'quality.staging.action_order'))->toBe('response_before_prerequisite')
        ->and(data_get($report, 'quality.characters.finding_indexes'))->toBe([0])
        ->and(data_get($report, 'quality.speech'))->toBe(['finding_indexes' => [2], 'timed_lines' => 1, 'outside_window' => [1], 'unresolved' => [2], 'near_silent' => [1, 2], 'repetitions' => 1])
        ->and(data_get($other, 'metrics.has_audio'))->toBeFalse()
        ->and(data_get($other, 'metrics.integrated_lufs'))->toBeNull()
        ->and(data_get($other, 'quality.characters.portrait_count'))->toBeNull()
        ->and(data_get($other, 'quality.editing.during_speech'))->toBeNull()
        ->and(data_get($other, 'inspection'))->toBeNull();
});

test('сравнение с архивом сохраняет отсутствующие измерения', function (): void {
    $disk = Storage::fake('local');
    $disk->put('series.csv', "candidates_per_min;median_gap_s;first_s;integrated_lufs;lra_lu\n10;0.5;0.3;-18;4\n20;2;1;-14;7\n");

    $status = Artisan::call('quality:archive', ['videos' => [base_path('tests/Fixtures/shot.mp4')], '--reference' => $disk->path('series.csv')]);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($status)->toBe(0)
        ->and(data_get($report, 'reference_percentiles.median_gap_s'))->toBe(50)
        ->and(data_get($report, 'reference_percentiles.candidates_per_min'))->toBe(0)
        ->and(data_get($report, 'reference_percentiles.first_s'))->toBeNull()
        ->and(data_get($report, 'reference_percentiles.integrated_lufs'))->toBeNull();
});

test('чужой отчёт и повреждённый профиль отклоняются до анализа', function (): void {
    $disk = Storage::fake('local');
    $disk->put('wrong.json', json_encode(['media_sha256' => hash('sha256', 'other'), 'findings' => []], JSON_THROW_ON_ERROR));
    $disk->put('empty.csv', 'series');
    $args = ['videos' => [base_path('tests/Fixtures/shot.mp4')]];
    Process::fake();

    $wrong = Artisan::call('quality:archive', [...$args, '--inspection' => [$disk->path('wrong.json')]]);
    $empty = Artisan::call('quality:archive', [...$args, '--reference' => $disk->path('empty.csv')]);

    expect([$wrong, $empty])->toBe([1, 1]);
    Process::assertNothingRan();
});

test('пересчитывает опоздание из слов и отклоняет чужую расшифровку', function (): void {
    $disk = Storage::fake('local');
    $path = $disk->path('speech.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=s=32x32:r=25:d=2', '-f', 'lavfi', '-i', 'anullsrc=d=2', '-threads', '1', $path])
        ->throw();
    $disk->put('plan.json', '{"dialogue":[{"text":"Wait","start_ms":0,"end_ms":400}]}');
    $words = [['text' => 'Wait', 'start_ms' => 600, 'end_ms' => 1000, 'probability' => 0.95]];
    $disk->put('transcript.json', json_encode(['transcript' => ['media_sha256' => hash_file('sha256', $path), 'words' => $words]], JSON_THROW_ON_ERROR));
    $args = ['videos' => [$path], '--plan' => $disk->path('plan.json'), '--transcript' => $disk->path('transcript.json')];

    $status = Artisan::call('quality:archive', $args);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $foreign = Artisan::call('quality:archive', [...$args, 'videos' => [base_path('tests/Fixtures/shot.mp4')]]);

    expect($status)->toBe(0)
        ->and(data_get($report, 'inspection.dialogue_timing.0.start_delta_ms'))->toBe(600)
        ->and(data_get($report, 'quality.speech.outside_window'))->toBe([1])
        ->and(data_get($report, 'quality.speech.near_silent'))->toBe([1])
        ->and($foreign)->toBe(1);
});

test('прикладывает локальное сравнение без заключения модели только к исходному видео и эталону', function (string $case): void {
    $disk = Storage::fake('local');
    $video = $disk->path('take.mp4');
    $disk->put('take.mp4', (string) file_get_contents(base_path('tests/Fixtures/shot.mp4')));
    $disk->put('portrait.png', (string) file_get_contents(base_path('tests/Fixtures/portrait.png')));
    $report = [
        'file' => 'take.mp4', 'media_sha256' => hash_file('sha256', $video),
        'references' => [['image' => $case === 'outside' ? '../portrait.png' : 'portrait.png',
            'sha256' => hash_file('sha256', $disk->path('portrait.png'))]],
        'characters' => [['character' => 'Актёр', 'candidate_frames' => 1]],
        'samples' => [['frame_ms' => 0]],
        'delivery' => ['status' => 'no_audio', 'segments' => []],
    ];
    $json = json_encode($report, JSON_THROW_ON_ERROR);
    $disk->put('measurements.jsonl', $case === 'duplicate' ? $json . "\n" . $json : $json);

    if ($case === 'changed') {
        $disk->put('portrait.png', 'changed');
    }

    if ($case === 'wrong') {
        $disk->put('take.mp4', 'changed');
    }

    $status = Artisan::call('quality:archive', ['videos' => [$video], '--performance' => $disk->path('measurements.jsonl')]);

    if ($case !== 'valid') {
        expect($status)->toBe(1);

        return;
    }

    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($status)->toBe(0)
        ->and(data_get($result, 'quality.characters.local_comparison.0.candidate_frames'))->toBe(1)
        ->and(data_get($result, 'quality.speech.intonation.status'))->toBe('no_audio')
        ->and(data_get($result, 'inspection'))->toBeNull();
})->with(['valid', 'outside', 'changed', 'wrong', 'duplicate']);

test('сводка связывает контур только с распознанной речью', function (): void {
    $disk = Storage::fake('local');
    $path = $disk->path('take.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=s=32x32:r=25:d=2', '-f', 'lavfi', '-i', 'anullsrc=d=2', '-threads', '1', $path])
        ->throw();
    $disk->put('portrait.png', (string) file_get_contents(base_path('tests/Fixtures/portrait.png')));
    $hash = hash_file('sha256', $path);
    $disk->put('inspection.json', json_encode(['media_sha256' => $hash, 'findings' => [], 'dialogue_timing' => [
        ['line' => 1, 'planned_start_ms' => 0, 'planned_end_ms' => 500, 'observed_start_ms' => 600, 'observed_end_ms' => 1500],
    ]], JSON_THROW_ON_ERROR));
    $disk->put('analysis.jsonl', json_encode([
        'file' => 'take.mp4', 'media_sha256' => $hash, 'references' => [
            ['image' => 'portrait.png', 'sha256' => hash_file('sha256', $disk->path('portrait.png'))],
        ], 'characters' => [], 'samples' => [['frame_ms' => 0]],
        'delivery' => ['status' => 'words_detected', 'segments' => [
            ['start_ms' => 0, 'end_ms' => 600, 'direction' => 'rising', 'words' => []],
            ['start_ms' => 800, 'end_ms' => 1400, 'direction' => 'falling', 'words' => [['text' => 'Hi']]],
        ]],
    ], JSON_THROW_ON_ERROR));

    $status = Artisan::call('quality:archive', ['videos' => [$path], '--performance' => $disk->path('analysis.jsonl'), '--inspection' => [$disk->path('inspection.json')]]);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($status)->toBe(0)
        ->and(data_get($result, 'quality.speech.intonation.segments.0.direction'))->toBeNull()
        ->and(data_get($result, 'quality.speech.intonation.segments.0.overlapping_lines'))->toBe([])
        ->and(data_get($result, 'quality.speech.intonation.segments.1.direction'))->toBe('falling')
        ->and(data_get($result, 'quality.speech.intonation.segments.1.overlapping_lines'))->toBe([1]);
});
