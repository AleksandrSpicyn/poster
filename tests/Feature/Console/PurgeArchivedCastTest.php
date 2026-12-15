<?php

declare(strict_types=1);

use App\Models\Character;
use App\Models\CharacterRevision;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Models\Series;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

use function Tests\Support\consoleCommand;

test('удаляет только проверенный архив сериала с привязками и файлами', function (): void {
    Storage::fake('local');
    $series = Series::factory()->create();
    $archived = Character::factory()->for($series)->create(['archived_at' => now()]);
    $active = Character::factory()->for($series)->create();
    $other = Character::factory()->create(['archived_at' => now()]);
    $revision = CharacterRevision::factory()->for($archived)->approved()->create();
    $archived->update(['current_revision_id' => $revision->id]);
    $audio = $revision->addMediaFromString('voice')->usingFileName('sample.wav')->toMediaCollection(CharacterRevision::PREVIOUS_VOICE_SAMPLES, 'local');
    $excerpt = dirname($audio->getPath()) . '/excerpt.wav';
    file_put_contents($excerpt, 'derived voice');
    $episode = Episode::factory()->for($series)->create();
    $script = EpisodeRevision::factory()->for($episode)->create();
    $script->characterRevisions()->attach($revision);
    $args = ['project' => $series->project_id, 'series' => $series->id];
    $command = 'series:purge-archived-cast';

    Artisan::call($command, $args);
    $manifest = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($manifest) || ! is_string($manifest['snapshot'] ?? null)) {
        throw new UnexpectedValueException('Missing snapshot in preview');
    }
    expect($manifest['media'])->toBe([$audio->id]);
    consoleCommand($command, [...$args, '--apply' => str_repeat('0', 64)])->assertFailed();
    expect(is_file($audio->getPath()))->toBeTrue();
    consoleCommand($command, [...$args, '--apply' => $manifest['snapshot']])->assertSuccessful();

    expect($archived->fresh())->toBeNull()
        ->and($revision->fresh())->toBeNull()
        ->and($audio->fresh())->toBeNull()
        ->and(is_file($audio->getPath()))->toBeFalse()
        ->and(is_file($excerpt))->toBeFalse()
        ->and($script->characterRevisions()->count())->toBe(0)
        ->and($active->fresh())->not->toBeNull()
        ->and($other->fresh())->not->toBeNull();
});
