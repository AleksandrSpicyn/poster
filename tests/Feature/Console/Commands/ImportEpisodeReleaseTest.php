<?php

declare(strict_types=1);

use App\Actions\Episodes\ImportEpisodeReleaseAction;
use App\Data\Episodes\ImportedEpisodeData;
use App\Enums\ChannelType;
use App\Enums\PublicationStatus;
use App\Models\Channel;
use App\Models\Episode;
use App\Models\PublicationRequest;
use App\Models\Series;
use App\Tasks\Publications\ClaimPublication;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

use function Tests\Support\consoleCommand;
use function Tests\Support\serialOperator;

test('импортирует выпуск один раз и ждёт публикации предыдущей части', function (): void {
    Storage::fake('local');
    $series = Series::factory()->recycle(serialOperator())->create(['automation_enabled' => false]);
    $channel = Channel::factory()->create(['project_id' => $series->project_id, 'type' => ChannelType::INSTAGRAM, 'credentials' => ['access_token' => 'test']]);
    $directory = sys_get_temp_dir() . '/episode-import-' . bin2hex(random_bytes(8));
    File::makeDirectory($directory);
    File::copy(base_path('tests/Fixtures/shot.mp4'), $directory . '/episode.mp4');
    File::put($directory . '/release.json', json_encode(['number' => 1, 'title' => 'Эпизод', 'caption' => 'Описание', 'duration_ms' => 1000,
        'source' => 'episode.mp4', 'tags' => ['сериал'], 'parts' => ['episode.mp4', 'episode.mp4']], JSON_THROW_ON_ERROR));
    $arguments = ['project' => $series->project_id, 'series' => $series->id, 'channel' => $channel->id, 'platform' => 'instagram',
        'manifest' => $directory . '/release.json', 'slot' => now()->subHour()->toIso8601String()];

    try {
        consoleCommand('episodes:import-release', $arguments)->assertSuccessful();
        consoleCommand('episodes:import-release', $arguments)->assertSuccessful();

        expect(Episode::query()->count())->toBe(1);
        $requests = PublicationRequest::query()->with('channel')->orderBy('part_number')->get();
        expect($requests)->toHaveCount(2);
        $first = $requests->firstOrFail();
        $second = $requests->where('part_number', 2)->firstOrFail();
        expect($second)->toBeInstanceOf(PublicationRequest::class);
        expect(app(ClaimPublication::class)->run($second))->toBeFalse();
        expect(app(ClaimPublication::class)->run($first))->toBeTrue();
        $first->update(['status' => PublicationStatus::PUBLISHED]);
        expect(app(ClaimPublication::class)->run($second))->toBeTrue();
    } finally {
        File::deleteDirectory($directory);
    }
});

test('отклоняет чужой канал до создания эпизода', function (): void {
    $series = Series::factory()->recycle(serialOperator())->create(['automation_enabled' => false]);
    $channel = Channel::factory()->create(['type' => ChannelType::YOUTUBE, 'credentials' => ['access_token' => 'test']]);
    $action = app(ImportEpisodeReleaseAction::class);
    $data = new ImportedEpisodeData(1, 'Episode', 'Caption', 1000, 'shot.mp4', [], ['shot.mp4']);

    expect(fn() => $action->run($series->project_id, $series->id, $channel->id, ChannelType::YOUTUBE, $data, base_path('tests/Fixtures'), now()))
        ->toThrow(RuntimeException::class, 'Release scope or channel connection is invalid.');

    expect(Episode::query()->count())->toBe(0);
});
