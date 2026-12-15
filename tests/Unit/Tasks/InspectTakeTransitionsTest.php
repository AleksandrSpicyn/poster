<?php

declare(strict_types=1);

use App\Tasks\Shots\InspectTakeTransitions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

test('измеряет переходы по времени видеокадра с ненулевым началом', function (string $effect, ?bool $flash): void {
    $path = sys_get_temp_dir() . '/' . uniqid('transition-', true) . '.mp4';

    try {
        $filter = 'color=black:s=96x64:r=10:d=2,' . $effect . ',setpts=PTS+2/TB';
        Process::run(['ffmpeg', '-v', 'error', '-nostdin', '-f', 'lavfi', '-i', $filter, '-copyts', '-fps_mode', 'passthrough', '-c:v', 'libx264', '-y', $path])
            ->throw();
        $origin = Process::run(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=start_time', '-of', 'csv=p=0', $path])
            ->throw()
            ->output();
        expect((float) trim($origin))->toBe(2.0);

        $events = (new InspectTakeTransitions())->run($path, 2000);

        if ($flash === null) {
            expect($events)->toBe([]);

            return;
        }
        expect($events)->toHaveCount(1);
        $cut = $events[0] ?? throw new RuntimeException('Missing transition.');
        expect($cut)->toMatchArray(['previous_frame_ms' => 900, 'frame_ms' => 1000, 'possible_flash' => $flash])
            ->and($cut['score'])->toBeGreaterThan(10.0);
    } finally {
        File::delete($path);
    }
})->with([
    'смена изображения' => ["drawbox=c=white:t=fill:enable='gte(t,1)'", false],
    'однокадровая вспышка' => ["drawbox=c=white:t=fill:enable='eq(n,10)'", true],
    'плавное изменение света' => ['fade=in:0:20:color=white', null],
    'плавное движение предмета' => ["geq=lum='if(between(X,T*20,T*20+15),180,20)':cb=128:cr=128", null],
]);

test('оставляет проверку недоступного видео неопределённой', function (): void {
    expect((new InspectTakeTransitions())->run('/missing-video.mp4', 1000))->toBeNull();
});
