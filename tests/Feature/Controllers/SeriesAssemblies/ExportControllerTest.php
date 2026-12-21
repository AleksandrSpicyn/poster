<?php

declare(strict_types=1);

use App\Actions\Series\BuildSeriesAssemblyAction;
use App\Data\Series\AcceptSeriesVideoData;
use App\Models\SeriesAssembly;
use App\Support\WorkspaceOwner;
use App\Tasks\Series\AcceptSeriesAssembly;
use App\Tasks\Series\SaveSeriesAssembly;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

use function Pest\Laravel\get;
use function Tests\Support\markSeriesBoundariesReviewed;
use function Tests\Support\singleVideoFixture;

test('подписанный экспорт доступен только для принятого неизменённого файла', function (string $disk): void {
    Storage::fake('local');
    Storage::fake('s3');
    config(['media-library.disk_name' => $disk]);
    $context = singleVideoFixture(disk: $disk);
    $assembly = app(SaveSeriesAssembly::class)->run($context['series']);
    app(BuildSeriesAssemblyAction::class)->run($assembly->id);
    $assembly->refresh();
    $media = $assembly->getFirstMedia(SeriesAssembly::VIDEO) ?? throw new LogicException('No media');
    $url = URL::temporarySignedRoute('series_assemblies.export', now()->addHour(), ['assembly' => $assembly->id, 'media' => $media->id, 'owner' => WorkspaceOwner::id($assembly)]);

    get($url)->assertNotFound();
    markSeriesBoundariesReviewed($assembly);
    app(AcceptSeriesAssembly::class)->run($assembly, new AcceptSeriesVideoData($assembly->lock_version, true, 'All seams reviewed.'), $context['user']);
    $content = Storage::disk($disk)->get($media->getPathRelativeToRoot()) ?? throw new LogicException('Missing object');
    $range = get($url, ['Range' => 'bytes=4-15'])->assertStatus(206)->assertHeader('Content-Length', '12');
    ob_start();

    try {
        $range->baseResponse->sendContent();
        expect(ob_get_contents())->toBe(substr($content, 4, 12));
    } finally {
        ob_end_clean();
    }
    $parameters = [
        'assembly' => $assembly->id,
        'media' => $media->id,
        'owner' => WorkspaceOwner::id($assembly),
    ];
    $signed = fn(string $checksum): string => URL::temporarySignedRoute('series_assemblies.export', now()->addHour(), [...$parameters, 'checksum' => $checksum]);
    $signedResponse = get($signed(hash('sha256', $content)))->assertOk();
    ob_start();

    try {
        $signedResponse->baseResponse->sendContent();
    } finally {
        ob_end_clean();
    }
    get($signed(str_repeat('0', 64)))->assertNotFound();
    get(route('series_assemblies.export', ['assembly' => $assembly, 'media' => $media, 'owner' => WorkspaceOwner::id($assembly)]))->assertForbidden();
    Storage::disk($disk)->put($media->getPathRelativeToRoot(), str_repeat('x', strlen($content)));
    get($url)->assertNotFound();
    expect(Storage::disk('local')->allFiles('media-http-exports'))->toBe([]);
})->with(['local', 's3']);
