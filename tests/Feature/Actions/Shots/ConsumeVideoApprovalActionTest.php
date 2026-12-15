<?php

declare(strict_types=1);

use App\Actions\Shots\ConsumeVideoApprovalAction;
use App\Actions\Shots\IssueVideoApprovalAction;
use App\Actions\Shots\PreviewVideoApprovalAction;
use App\Classes\Billing\LooplingQuote;
use App\Classes\Story\Snapshot;
use App\Data\Shots\IssueVideoApprovalData;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Jobs\SubmitShotGenerationJob;
use App\Models\Prompt;
use App\Models\Shot;
use App\Support\Integrations\Payload;
use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Tests\Support\episodeHttpFixture;

test('два процесса используют одно разрешение с одной постановкой в очередь', function (): void {
    $disk = Storage::fake('local');
    $disk->put('approval.sqlite', '');

    $database = $disk->path('approval.sqlite');
    $previous = DB::getDefaultConnection();
    $connection = ['driver' => 'sqlite', 'database' => $database, 'foreign_key_constraints' => true, 'busy_timeout' => 5000, 'transaction_mode' => 'IMMEDIATE'];
    config(['database.connections.approval_test' => $connection]);
    DB::setDefaultConnection('approval_test');

    try {
        Artisan::call('migrate', ['--database' => 'approval_test', '--force' => true]);
        $ctx = episodeHttpFixture();
        $shot = $ctx['shot'];
        $series = $ctx['episode']->series()->firstOrFail();
        $project = $series->project()->firstOrFail();
        $snapshot = ['video_prompt' => 'Героиня застёгивает ремень.', 'characters' => [],
            'video' => ['provider' => 'loopling', 'model' => 'magi-2', 'duration' => 10,
                'aspect_ratio' => '9:16', 'resolution' => '1080p', 'generate_audio' => true],
            'loopling_quote' => LooplingQuote::forClip('magi-2', '1080p', 10, null)];
        $take = Prompt::factory()->for($project)->for($shot)->create(['input_hash' => Snapshot::hash($snapshot)]);
        $take->addMedia(base_path('tests/Fixtures/portrait.png'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_IMAGE);
        $job = $take->generationOperations()->create(['stage' => GenerationOperationStage::VIDEO,
            'status' => GenerationOperationStatus::FRAME_REVIEW, 'request_key' => 'race',
            'idempotency_key' => 'race', 'request_snapshot' => $snapshot]);
        $preview = app(PreviewVideoApprovalAction::class)->run($series, $take, $job, null);
        $grant = app(IssueVideoApprovalAction::class)->run(
            $series,
            $take,
            $job,
            $ctx['user'],
            new IssueVideoApprovalData($preview['input_hash'], $preview['frame_sha256'], $preview['payload_hash'], 100),
        );
        $shotId = $shot->id;
        $jobId = $job->id;
        $projectId = $project->id;
        $seriesId = $series->id;

        $consume = concurrentApprovalRequest($connection, $projectId, $seriesId, $shotId, $jobId, $grant);
        /** @var list<array{id:int,dispatched:int}> $responses */
        $responses = app(ProcessDriver::class)->run([$consume, $consume]);

        expect(array_column($responses, 'id'))->toBe([$jobId, $jobId])
            ->and(array_sum(array_column($responses, 'dispatched')))->toBe(1)
            ->and($job->refresh()->status)->toBe(GenerationOperationStatus::PLANNED);
    } finally {
        DB::purge('approval_test');
        DB::setDefaultConnection($previous);
        $disk->delete($disk->files());
    }
});

/** @param array{driver:string,database:string,foreign_key_constraints:bool,busy_timeout:int,transaction_mode:string} $connection
 * @param array<string, mixed> $grant
 */
function concurrentApprovalRequest(array $connection, int $projectId, int $seriesId, int $shotId, int $jobId, array $grant): Closure
{
    return static function () use ($connection, $projectId, $seriesId, $shotId, $jobId, $grant): array {
        config(['database.connections.approval_test' => $connection]);
        DB::setDefaultConnection('approval_test');
        Http::preventStrayRequests();
        $bus = Bus::fake();
        $shot = Shot::query()->findOrFail($shotId);
        $marker = $connection['database'] . '.ready.';
        touch($marker . getmypid());
        $deadline = microtime(true) + 5;

        while (count(glob($marker . '*') ?: []) < 2) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Второй процесс не дошёл до проверки разрешения.');
            }
            usleep(1000);
        }

        try {
            $result = app(ConsumeVideoApprovalAction::class)->run($shot, $projectId, $seriesId, $jobId, Payload::string($grant['id'], 'id'), Payload::string($grant['hash'], 'hash'));
        } catch (QueryException $exception) {
            throw new RuntimeException($exception->getMessage(), previous: $exception);
        }

        return ['id' => $result->id, 'dispatched' => $bus->dispatched(SubmitShotGenerationJob::class)->count()];
    };
}
