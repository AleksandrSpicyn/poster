<?php

declare(strict_types=1);

use App\Actions\Episodes\ApproveEpisodeScriptAction;
use App\Actions\Episodes\SaveEpisodeScriptAction;
use App\Data\Episodes\SaveEpisodeScriptData;
use App\Enums\AssemblyStatus;
use App\Enums\EpisodeValidity;
use App\Enums\RevisionStatus;
use App\Models\Episode;
use App\Models\EpisodeAssembly;
use App\Models\EpisodeRevision;
use App\Tasks\Shots\AssertShotGenerationContext;
use Illuminate\Validation\ValidationException;

use function Tests\Support\serialOperator;
use function Tests\Support\storyFixture;
use function Tests\Support\storyScriptPayload;

test('утверждает текущую версию без изменения канона', function (): void {
    ['episode' => $episode, 'character' => $character] = storyFixture();
    $user = serialOperator();
    $revision = app(SaveEpisodeScriptAction::class)->run($episode, SaveEpisodeScriptData::validateAndCreate([
        'script' => storyScriptPayload($character), 'lock_version' => 0,
    ]));

    app(ApproveEpisodeScriptAction::class)->run($revision, $user);
    app(ApproveEpisodeScriptAction::class)->run($revision->refresh(), $user);

    expect($revision->refresh()->status)->toBe(RevisionStatus::APPROVED);
    expect($revision->approved_by)->toBe($user->id);
    expect($episode->series?->canonical_assembly_id)->toBeNull();
});

test('не утверждает сценарий после изменения паспорта сериала', function (): void {
    ['episode' => $episode, 'character' => $character] = storyFixture();
    $revision = app(SaveEpisodeScriptAction::class)->run($episode, SaveEpisodeScriptData::validateAndCreate([
        'script' => storyScriptPayload($character), 'lock_version' => 0,
    ]));
    $episode->series?->increment('specification_version');

    expect(fn() => app(ApproveEpisodeScriptAction::class)->run($revision, serialOperator()))->toThrow(ValidationException::class);

    expect($revision->refresh()->status)->toBe(RevisionStatus::DRAFT);
});

function pendingContinuation(): EpisodeRevision
{
    ['episode' => $previous, 'character' => $character] = storyFixture();
    $source = EpisodeRevision::factory()
        ->for($previous)
        ->create();
    $assembly = EpisodeAssembly::factory()
        ->for($source)
        ->create(['status' => AssemblyStatus::ACCEPTED, 'continuity_snapshot' => ['confirmed_events' => 'The key is found.']]);
    $previous->update(['accepted_assembly_id' => $assembly->id]);
    $episode = Episode::factory()->create([
        'series_id' => $previous->series_id,
        'number' => 2,
        'predecessor_episode_id' => $previous->id,
        'validity' => EpisodeValidity::REQUIRES_REVIEW,
    ]);

    return app(SaveEpisodeScriptAction::class)->run($episode, SaveEpisodeScriptData::validateAndCreate([
        'script' => storyScriptPayload($character), 'lock_version' => 0,
    ]));
}

test('открывает генерацию продолжения при актуальном сценарии', function (RevisionStatus $status): void {
    $revision = pendingContinuation();
    $revision->update(['status' => $status]);

    $actor = serialOperator();
    $episode = $revision->episode()->firstOrFail();
    $version = $episode->lock_version;
    $shot = $revision->scenes->firstOrFail()->shots->firstOrFail();

    app(ApproveEpisodeScriptAction::class)->run($revision, $actor);
    app(ApproveEpisodeScriptAction::class)->run($revision, $actor);

    expect($episode->refresh()->lock_version)->toBe($version + 1);
    expect(app(AssertShotGenerationContext::class)->run($shot)->id)->toBe($shot->id);
})->with([RevisionStatus::DRAFT, RevisionStatus::APPROVED]);

test('блокирует продолжение с устаревшим источником', function (): void {
    $revision = pendingContinuation();
    $revision->update(['source_assembly_id' => null]);

    expect(fn() => app(ApproveEpisodeScriptAction::class)->run($revision, serialOperator()))
        ->toThrow(ValidationException::class);

    expect($revision->episode()->firstOrFail()->validity)->toBe(EpisodeValidity::REQUIRES_REVIEW);
});

test('не восстанавливает ранее принятую сборку при утверждении сценария', function (): void {
    $revision = pendingContinuation();
    $assembly = EpisodeAssembly::factory()
        ->for($revision)
        ->create(['status' => AssemblyStatus::ACCEPTED]);
    $revision->episode()->firstOrFail()->update(['accepted_assembly_id' => $assembly->id]);

    app(ApproveEpisodeScriptAction::class)->run($revision, serialOperator());

    expect($revision->episode()->firstOrFail()->validity)->toBe(EpisodeValidity::REQUIRES_REVIEW);
});
