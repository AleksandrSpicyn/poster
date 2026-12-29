<?php

declare(strict_types=1);

use App\Enums\AssemblyStatus;
use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\GetEpisode;
use App\Models\Episode;
use App\Models\EpisodeAssembly;
use App\Models\EpisodeRevision;
use App\Models\PublicationRequest;
use App\Models\Series;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

use function Tests\Support\consoleCommand;
use function Tests\Support\serialOperator;

/** @return array{project:int,series:int,episode:int,version:int,file:string,sha256:string} */
function assemblyImportArguments(): array
{
    Storage::fake('local');
    $owner = serialOperator();
    $series = Series::factory()->recycle($owner)->create();
    $episode = Episode::factory()->for($series)->create();
    $revision = EpisodeRevision::factory()->for($episode)->approved()->create([
        'approved_by' => $owner->id,
        'context_snapshot' => ['specification_version' => $series->specification_version],
    ]);
    $episode->update(['current_revision_id' => $revision->id]);
    $path = base_path('tests/Fixtures/shot.mp4');

    return ['project' => $series->project_id, 'series' => $series->id, 'episode' => $episode->id,
        'version' => $revision->number, 'file' => $path, 'sha256' => (string) hash_file('sha256', $path)];
}

test('сохраняет монтаж и продолжение один раз без приёмки и публикации', function (): void {
    $arguments = assemblyImportArguments();

    consoleCommand('episodes:import-assembly', $arguments)->assertSuccessful();
    consoleCommand('episodes:import-assembly', $arguments)->assertSuccessful();

    $assembly = EpisodeAssembly::query()->sole();
    config(['production.mcp_read_project_id' => $arguments['project']]);
    PosterServer::tool(GetEpisode::class, [
        'project_id' => $arguments['project'], 'series_id' => $arguments['series'], 'episode_id' => $arguments['episode'],
    ])->assertStructuredContentCount(1, 'assemblies')
        ->assertStructuredContentPath('assemblies.0.id', $assembly->id)
        ->assertStructuredContentPath('assemblies.0.status', 'ready')
        ->assertStructuredContentPath('assemblies.0.import_sha256', $arguments['sha256'])
        ->assertStructuredContentPath('assemblies.0.duration_ms', 1000);

    expect($assembly->status)->toBe(AssemblyStatus::READY)
        ->and($assembly->duration_ms)->toBe(1000)
        ->and($assembly->manifest['requires_audio_review'])->toBeTrue()
        ->and(hash_file('sha256', $assembly->getFirstMediaPath(EpisodeAssembly::VIDEO)))->toBe($arguments['sha256'])
        ->and($assembly->getFirstMediaPath(EpisodeAssembly::CONTINUATION_FRAME))->toBeFile()
        ->and($assembly->getFirstMediaPath(EpisodeAssembly::CONTINUATION_TAIL))->toBeFile()
        ->and($arguments['file'])->toBeFile()
        ->and(Episode::query()->sole()->accepted_assembly_id)->toBeNull()
        ->and(PublicationRequest::query()->exists())->toBeFalse();
});

test('отклоняет чужой сериал, другую версию и заменённый файл', function (string $field): void {
    $arguments = assemblyImportArguments();
    $arguments[$field] = match ($field) {
        'series' => Series::factory()->create()->id,
        'version' => $arguments['version'] + 1,
        default => str_repeat('0', 64),
    };

    expect(fn() => consoleCommand('episodes:import-assembly', $arguments)->execute())->toThrow(RuntimeException::class);
    expect(EpisodeAssembly::query()->exists())->toBeFalse();
})->with(['series', 'version', 'sha256']);

test('откатывает импорт при устаревшем контексте', function (): void {
    $arguments = assemblyImportArguments();
    Series::query()->whereKey($arguments['series'])->increment('continuity_version');

    expect(fn() => consoleCommand('episodes:import-assembly', $arguments)->execute())->toThrow(ValidationException::class);
    expect(EpisodeAssembly::query()->exists())->toBeFalse();
});
