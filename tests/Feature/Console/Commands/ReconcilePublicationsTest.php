<?php

declare(strict_types=1);

use App\Enums\PublicationStatus;
use App\Jobs\FinishEpisodePublicationJob;
use App\Jobs\PublishEpisodeJob;
use App\Models\Channel;
use App\Models\Prompt;
use App\Models\PublicationRequest;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\artisan;
use function Tests\Support\workspaceOwner;

test('планировщик не дублирует ожидающие задачи публикации и проверки', function (): void {
    $owner = workspaceOwner();
    $channel = Channel::factory()->recycle($owner)->create();

    foreach ([PublicationStatus::PLANNED, PublicationStatus::PLANNED, PublicationStatus::PROCESSING, PublicationStatus::SUBMISSION_UNKNOWN] as $status) {
        PublicationRequest::query()->create([
            'created_by' => $owner->id,
            'channel_id' => $channel->id,
            'prompt_id' => Prompt::factory()->recycle($owner)->create()->id,
            'status' => $status,
            'payload' => ['title' => 'Test publication'],
            'container_id' => $status === PublicationStatus::PROCESSING ? 'test-container' : null,
            'submitted_at' => $status === PublicationStatus::PROCESSING ? now()->subMinutes(6) : null,
        ]);
    }

    config(['queue.default' => 'database', 'cache.default' => 'database']);
    DB::table('jobs')->delete();

    for ($tick = 0; $tick < 3; $tick++) {
        artisan('app:reconcile-publications')->assertSuccessful();
    }

    $jobs = DB::table('jobs')
        ->pluck('payload')
        ->countBy(fn(string $payload): string => json_decode($payload, true, 512, JSON_THROW_ON_ERROR)['displayName']);

    expect($jobs->all())->toEqual([PublishEpisodeJob::class => 2, FinishEpisodePublicationJob::class => 1]);
});

test('откат транзакции не оставляет блокировку уникальной задачи', function (): void {
    config(['queue.default' => 'database']);

    DB::beginTransaction();
    PublishEpisodeJob::dispatch(101)->afterCommit();
    expect(DB::table('jobs')->count())->toBe(0);
    DB::rollBack();

    PublishEpisodeJob::dispatch(101)->afterCommit();
    expect(DB::table('jobs')->count())->toBe(1);
});
