<?php

declare(strict_types=1);

use App\Models\Project;
use Illuminate\Support\Facades\Storage;

use function Tests\Support\consoleCommand;

test('сверяет пакет и возвращает локальные указатели даже без S3', function (): void {
    $local = Storage::fake('local');
    $remote = Storage::fake('s3');
    $project = Project::factory()->create();
    $bytes = file_get_contents(base_path('tests/Fixtures/portrait.png'));
    expect($bytes)->toBeString();
    $media = $project->addMediaFromString($bytes)->usingFileName('cover.png')->toMediaCollection(Project::COVER, 'local');
    $key = $media->getPathRelativeToRoot();
    $conversion = $media->id . '/conversions/cover-preview.png';
    $local->put($conversion, 'derived bytes');
    $remote->put($key, $bytes);
    $remote->put($conversion, 'derived bytes');
    $args = ['batch' => 'test-cover', '--id' => [(string) $media->id]];

    consoleCommand('media:s3-cutover', $args)->assertSuccessful();
    expect($media->refresh()->disk)->toBe('local');
    $local->assertMissing('media-s3-journal/test-cover.json');

    consoleCommand('media:s3-cutover', [...$args, '--apply' => true])->assertSuccessful();
    expect($media->refresh()->disk)->toBe('s3')->and($media->conversions_disk)->toBe('s3')
        ->and($media->getCustomProperty('checksum'))->toBe(hash('sha256', $bytes));
    $local->assertExists([$key, $conversion, 'media-s3-journal/test-cover.json']);
    $remote->assertExists([$key, $conversion]);

    $unavailable = Mockery::mock($remote);
    $unavailable->shouldReceive('size')->never();
    $unavailable->shouldReceive('readStream')->never();
    Storage::set('s3', $unavailable);
    consoleCommand('media:s3-cutover', ['batch' => 'test-cover', '--rollback' => true])->assertSuccessful();
    expect($media->refresh()->disk)->toBe('local')->and($media->conversions_disk)->toBe('local');
    $local->assertExists([$key, $conversion]);
});

test('несовпадающая конверсия запрещает переключение всего пакета', function (): void {
    $local = Storage::fake('local');
    $remote = Storage::fake('s3');
    $bytes = file_get_contents(base_path('tests/Fixtures/portrait.png'));
    expect($bytes)->toBeString();
    $media = Project::factory()->create()->addMediaFromString($bytes)->usingFileName('cover.png')->toMediaCollection(Project::COVER);
    $other = Project::factory()->create()->addMediaFromString($bytes)->usingFileName('cover.png')->toMediaCollection(Project::COVER);
    $remote->put($media->getPathRelativeToRoot(), $bytes);
    $remote->put($other->getPathRelativeToRoot(), $bytes);
    $conversion = $other->id . '/conversions/cover-preview.png';
    $local->put($conversion, 'abc');
    $remote->put($conversion, 'xyz');

    consoleCommand('media:s3-cutover', ['batch' => 'bad-copy', '--id' => [(string) $media->id, (string) $other->id], '--apply' => true])->assertFailed();

    expect($media->refresh()->disk)->toBe('local')->and($other->refresh()->disk)->toBe('local');
    $local->assertMissing('media-s3-journal/bad-copy.json');
});

test('ограничение объёма проверяется до первого чтения S3', function (): void {
    $local = Storage::fake('local');
    $remote = Mockery::mock(Storage::fake('s3'));
    $remote->shouldReceive('size')->never();
    $remote->shouldReceive('readStream')->never();
    Storage::set('s3', $remote);
    $file = base_path('tests/Fixtures/portrait.png');
    $media = Project::factory()->create()->addMedia($file)->preservingOriginal()->toMediaCollection(Project::COVER);

    consoleCommand('media:s3-cutover', ['batch' => 'limited-copy', '--id' => [(string) $media->id],
        '--max-bytes' => '1', '--apply' => true])->assertFailed();

    expect($media->refresh()->disk)->toBe('local');
    $local->assertMissing('media-s3-journal/limited-copy.json');
});
