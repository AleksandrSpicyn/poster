<?php

declare(strict_types=1);

use App\Actions\Episodes\GenerateEpisodeScriptAction;
use App\Models\Prompt;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;

use function Tests\Support\fakeCodex;
use function Tests\Support\serialOperator;
use function Tests\Support\storyFixture;
use function Tests\Support\storyScriptPayload;

test('генерирует структурированный черновик без изображения и видео', function (): void {
    ['episode' => $episode, 'character' => $character] = storyFixture();
    $payload = storyScriptPayload($character);
    data_set($payload, 'scenes.0.shots.0.direction', [
        'visible_character_ids' => [$character->character_id], 'reference_ids' => [], 'notes' => 'Hold on the open door.',
    ]);
    data_set($payload, 'scenes.0.shots.0.dialogue', [
        ['character_id' => $character->character_id, 'text' => 'Come in.', 'delivery' => 'A quick, low invitation.', 'start_ms' => 1000, 'end_ms' => 2000],
    ]);
    Http::fake();
    fakeCodex(function (PendingProcess $process) use ($payload): ProcessResult {
        File::put(($process->path ?? '') . '/result.json', json_encode($payload, JSON_THROW_ON_ERROR));

        return Process::result();
    });

    $revision = app(GenerateEpisodeScriptAction::class)->run($episode, 'Find the key.', 0, serialOperator());

    $shot = $revision->scenes()->sole()->shots()->sole();
    expect($shot->direction()?->use_video_references)->toBeTrue()
        ->and($shot->direction()?->visible_character_ids)->toBe([$character->character_id])
        ->and($shot->dialogue[0]['text'])->toBe('Come in.')
        ->and($shot->dialogue[0]['delivery'])->toBe('A quick, low invitation.')
        ->and($shot->dialogue[0]['start_ms'])->toBe(1000);
    expect($revision->title)->toBe('The locked door');
    expect($revision->scenes()->count())->toBe(1);
    expect(Prompt::query()->exists())->toBeFalse();
    Http::assertNothingSent();
});

test('синхронная генерация проверяет оператора до вызова Codex', function (): void {
    ['episode' => $episode] = storyFixture();
    $user = User::factory()->create();
    config(['services.admin.email' => 'owner@example.test', 'horizon.allowed_emails' => []]);
    Process::fake();
    Http::fake();

    expect(fn() => app(GenerateEpisodeScriptAction::class)->run($episode, 'Find the key.', 0, $user))
        ->toThrow(AuthorizationException::class);

    expect($episode->revisions()->exists())->toBeFalse();
    Process::assertNothingRan();
    Http::assertNothingSent();
});

test('останавливает непригодную реплику до сохранения сценария', function (string $text, ?string $delivery): void {
    ['episode' => $episode, 'character' => $character] = storyFixture();
    $payload = storyScriptPayload($character);
    data_set($payload, 'scenes.0.shots.0.dialogue', [
        ['character_id' => $character->character_id, 'text' => $text, 'delivery' => $delivery, 'start_ms' => 1000, 'end_ms' => 1500],
    ]);
    fakeCodex(function (PendingProcess $process) use ($payload): ProcessResult {
        File::put(($process->path ?? '') . '/result.json', json_encode($payload, JSON_THROW_ON_ERROR));

        return Process::result();
    });

    expect(fn() => app(GenerateEpisodeScriptAction::class)->run($episode, 'Find the key.', 0, serialOperator()))
        ->toThrow(ValidationException::class);

    expect($episode->revisions()->exists())->toBeFalse();
})->with([
    'неверный язык' => ['Где находится ключ?', 'Quietly.'],
    'не хватает времени' => ['You should really come and see what just happened here.', 'A deliberate whisper.'],
    'нет указания для исполнения' => ['Come in.', null],
    'пробелы вместо ремарки' => ['Come in.', '   '],
]);
