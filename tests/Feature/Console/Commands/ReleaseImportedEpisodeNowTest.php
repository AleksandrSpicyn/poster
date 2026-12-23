<?php

declare(strict_types=1);

use App\Actions\Episodes\ImportEpisodeReleaseAction;
use App\Actions\Episodes\ReleaseImportedEpisodeNowAction;
use App\Data\Episodes\ImportedEpisodeData;
use App\Enums\ChannelType;
use App\Enums\PublicationStatus;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PublicationRequest;
use App\Models\Series;
use App\Tasks\Publications\ClaimPublication;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Tests\Support\consoleCommand;
use function Tests\Support\serialOperator;

function importYoutubeReleasePair(): array
{
    $disk = Storage::fake('local');
    Storage::fake('s3');
    config(['media-library.disk_name' => 's3']);
    $owner = serialOperator();
    $series = Series::factory()->recycle($owner)->create(['automation_enabled' => false]);
    $channel = Channel::factory()->create(['project_id' => $series->project_id, 'type' => ChannelType::YOUTUBE, 'credentials' => ['access_token' => 'fixture']]);
    $directory = $disk->path('release-fixture');
    File::ensureDirectoryExists($directory);
    File::copy(base_path('tests/Fixtures/shot.mp4'), $directory . '/episode.mp4');
    $import = app(ImportEpisodeReleaseAction::class);
    $firstSlot = now()->addDay();
    $secondSlot = $firstSlot->copy()->addMinutes(5);

    foreach ([1 => $firstSlot, 2 => $secondSlot] as $number => $at) {
        $import->run(
            $series->project_id,
            $series->id,
            $channel->id,
            ChannelType::YOUTUBE,
            new ImportedEpisodeData($number, 'Episode ' . $number, 'Caption', 1000, 'episode.mp4', [], ['episode.mp4']),
            $directory,
            $at,
        );
    }

    return [$owner, $series, $channel, ...PublicationRequest::query()->with('channel')->orderBy('id')->get()->all()];
}

test('ускоряет только выбранную исходную заявку без внешних вызовов и дублей', function (): void {
    [$owner, $series, $channel, $first, $second] = importYoutubeReleasePair();
    Bus::fake();
    $payload = $first->payload;
    $slot = $first->scheduled_at->copy();
    $secondSlot = $second->scheduled_at->copy();

    consoleCommand('publications:release-import-now', [
        'request' => $first->id, 'series' => $series->id, 'channel' => $channel->id,
        'media' => $payload['media_id'], 'sha256' => $payload['sha256'],
        'expected_slot' => $slot->toIso8601String(), 'owner' => $owner->id,
    ])->assertSuccessful();

    $first->refresh();
    $second->refresh();
    expect($first->status)->toBe(PublicationStatus::PLANNED)
        ->and($first->submitted_at)->toBeNull()
        ->and($first->scheduled_at->isFuture())->toBeFalse()
        ->and($first->payload)->toBe($payload)
        ->and($second->scheduled_at->equalTo($secondSlot))->toBeTrue()
        ->and(PublicationRequest::query()->count())->toBe(2);
    expect(app(ClaimPublication::class)->run($first))->toBeTrue();
    expect(app(ClaimPublication::class)->run($first))->toBeFalse();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('не ускоряет следующий выпуск до подтверждения предыдущего', function (): void {
    [$owner, $series, $channel, $first, $second] = importYoutubeReleasePair();
    $slot = $second->scheduled_at->copy();
    $action = app(ReleaseImportedEpisodeNowAction::class);
    $release = fn() => $action->run($second->id, $series->id, $channel->id, $second->payload['media_id'], $second->payload['sha256'], $slot, $owner);

    expect($release)->toThrow(RuntimeException::class, 'The preceding episode has not been published.');
    expect($second->fresh()->scheduled_at->equalTo($slot))->toBeTrue();
    $first->update(['status' => PublicationStatus::PUBLISHED, 'published_at' => now()]);
    expect($release)->toThrow(RuntimeException::class, 'The preceding episode has no matching YouTube receipt.');
    Post::factory()->create(['channel_id' => $channel->id, 'episode_assembly_id' => $first->episode_assembly_id, 'publication_request_id' => $first->id, 'external_id' => 'testVideo01']);
    $release();
    expect($second->fresh()->scheduled_at->isFuture())->toBeFalse();
    Http::assertNothingSent();
});

test('не повторяет неопределённую отправку и отклоняет изменённую привязку', function (): void {
    [$owner, $series, $channel, $first] = importYoutubeReleasePair();
    $slot = $first->scheduled_at->copy();
    $action = app(ReleaseImportedEpisodeNowAction::class);
    $release = fn(string $checksum) => $action->run($first->id, $series->id, $channel->id, $first->payload['media_id'], $checksum, $slot, $owner);

    expect(fn() => $release(str_repeat('0', 64)))->toThrow(RuntimeException::class, 'The imported release fingerprint changed.');
    $first->update(['status' => PublicationStatus::SUBMISSION_UNKNOWN, 'submitted_at' => now()]);
    expect(fn() => $release($first->payload['sha256']))->toThrow(RuntimeException::class, 'The exact future request is no longer eligible.');
    expect($first->fresh()->scheduled_at->equalTo($slot))->toBeTrue();
    Http::assertNothingSent();
});

test('не делает второй запрос срочным если у канала есть готовая или неизвестная отправка', function (): void {
    [$owner, $series, $channel, $first, $otherRequest] = importYoutubeReleasePair();
    $otherRequest->update(['scheduled_at' => now()->subMinute()]);
    $slot = $first->scheduled_at->copy();
    $action = app(ReleaseImportedEpisodeNowAction::class);
    $release = fn() => $action->run($first->id, $series->id, $channel->id, $first->payload['media_id'], $first->payload['sha256'], $slot, $owner);

    expect($release)->toThrow(RuntimeException::class, 'The channel already has ready or unconfirmed work.');
    $otherRequest->update(['status' => PublicationStatus::SUBMISSION_UNKNOWN, 'scheduled_at' => now()->addDay()]);
    expect($release)->toThrow(RuntimeException::class, 'The channel already has ready or unconfirmed work.');
    expect($first->fresh()->scheduled_at->equalTo($slot))->toBeTrue();
    Http::assertNothingSent();
});
