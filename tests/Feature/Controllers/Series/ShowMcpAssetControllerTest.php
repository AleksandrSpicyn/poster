<?php

declare(strict_types=1);

use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\GetAsset;
use App\Models\Project;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;
use function Pest\Laravel\travel;
use function Tests\Support\episodeHttpFixture;
use function Tests\Support\serialReferenceMedia;

test('ссылка открывает закреплённые байты на пять минут', function (bool $legacy): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $asset = serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());

    if ($legacy) {
        $asset->forgetCustomProperty('checksum')->save();
    } else {
        $asset->setCustomProperty('checksum', hash_file('sha256', $asset->getPath()))->save();
    }
    config(['production.mcp_read_project_id' => $series->project_id]);
    $url = '';
    PosterServer::tool(GetAsset::class, ['project_id' => $series->project_id, 'series_id' => $series->id, 'asset_id' => $asset->id])
        ->assertStructuredContentPath('download_url', function (string $value) use (&$url): bool {
            $url = $value;

            return str_contains($url, '/mcp/assets/');
        });

    get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    config(['production.mcp_read_project_id' => Project::factory()->create(['owner_id' => $series->project()->firstOrFail()->owner_id])->id]);
    get($url)->assertOk();
    config(['production.mcp_read_project_id' => Project::factory()->create()->id]);
    get($url)->assertNotFound();
    config(['production.mcp_read_project_id' => null]);
    get($url)->assertNotFound();
    config(['production.mcp_read_project_id' => $series->project_id]);
    travel(6)->minutes();
    get($url)->assertForbidden();
})->with([false, true]);
