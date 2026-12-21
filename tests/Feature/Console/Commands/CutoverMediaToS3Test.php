<?php

declare(strict_types=1);

use App\Models\Project;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Promise\FulfilledPromise;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\RequestInterface;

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

test('переключает по приватной квитанции только после проверки текущей версии S3 без скачивания', function (): void {
    $local = Storage::fake('local');
    $media = Project::factory()->create()->addMedia(base_path('tests/Fixtures/portrait.png'))->preservingOriginal()->usingFileName('asset.png')->toMediaCollection(Project::COVER, 'local');
    $key = $media->getPathRelativeToRoot();
    $conversion = $media->id . '/conversions/preview.txt';
    $local->put($conversion, 'conversion');
    $remoteRoot = 'migration/private';
    $bucket = 'test-receipt-bucket';
    config(['filesystems.disks.s3.root' => $remoteRoot, 'filesystems.disks.s3.bucket' => $bucket]);

    $receipt = [];

    foreach ([$key, $conversion] as $file) {
        $path = $local->path($file);
        $stat = stat($path);
        expect($stat)->toBeArray();
        $receipt[$file] = [
            'object' => $remoteRoot . '/' . $file,
            'version' => $file === $key ? 'original-id' : 'conversion-id',
            'size' => $stat['size'],
            'etag' => md5_file($path),
            'sha256' => hash_file('sha256', $path),
            'stat' => [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'] * 1_000_000_000, $stat['ctime'] * 1_000_000_000],
        ];
    }

    $proof = $local->path('proof.json');
    $arguments = ['batch' => 'receipt-check', '--id' => [(string) $media->id], '--receipt' => $proof];
    $writeProof = function (array $row) use ($media, $proof): void {
        file_put_contents($proof, json_encode(['proof_version' => 1, 'media' => [$media->id => $row]], JSON_THROW_ON_ERROR));
        chmod($proof, 0600);
    };
    $heads = [];
    $mismatch = true;
    $client = new S3Client([
        'region' => 'us-east-1', 'version' => 'latest', 'credentials' => ['key' => 'fake', 'secret' => 'fake'],
        'handler' => function (CommandInterface $command, RequestInterface $request) use (&$heads, &$mismatch, $bucket, $remoteRoot, $receipt, $conversion) {
            expect($command->getName())->toBe('HeadObject')
                ->and($request->getMethod())->toBe('HEAD')->and($command['Bucket'])->toBe($bucket)
                ->and($command->hasParam('VersionId'))->toBeFalse();
            $object = (string) $command['Key'];
            expect($object)->toStartWith($remoteRoot . '/');
            $file = substr($object, strlen($remoteRoot) + 1);
            $heads[] = $file;
            $entry = $receipt[$file];

            return new FulfilledPromise(new Result(['ContentLength' => $entry['size'], 'ETag' => '"' . $entry['etag'] . '"',
                'VersionId' => $mismatch && $file === $conversion ? 'newer-version' : $entry['version']]));
        },
    ]);
    $remote = Mockery::mock(AwsS3V3Adapter::class);
    $remote->shouldReceive('getClient')->andReturn($client);
    $remote->shouldReceive('readStream')->never();
    Storage::set('s3', $remote);
    $writeProof($receipt);

    consoleCommand('media:s3-cutover', [...$arguments, '--apply' => true])->assertFailed();
    expect($heads)->toBe([$key, $conversion])->and($media->refresh()->disk)->toBe('local');
    $local->assertMissing('media-s3-journal/receipt-check.json');

    $heads = [];
    $writeProof([$key => $receipt[$key]]);
    consoleCommand('media:s3-cutover', [...$arguments, '--apply' => true])->assertFailed();
    expect($heads)->toBe([]);

    $writeProof(array_replace($receipt, [$key => array_replace($receipt[$key], ['sha256' => str_repeat('0', 64)])]));
    consoleCommand('media:s3-cutover', [...$arguments, '--apply' => true])->assertFailed();
    expect($heads)->toBe([]);

    $writeProof($receipt);
    $mismatch = false;
    consoleCommand('media:s3-cutover', [...$arguments, '--apply' => true])->assertSuccessful();
    expect($heads)->toBe([$key, $conversion])->and($media->refresh()->disk)->toBe('s3')->and($media->conversions_disk)->toBe('s3');
    $local->assertExists([$key, $conversion, 'media-s3-journal/receipt-check.json']);

    consoleCommand('media:s3-cutover', ['batch' => 'receipt-check', '--rollback' => true])->assertSuccessful();
    expect($heads)->toBe([$key, $conversion])->and($media->refresh()->disk)->toBe('local');
    $local->assertExists([$key, $conversion]);
});
