<?php

declare(strict_types=1);

use App\Actions\Episodes\ApproveEpisodeScriptAction;
use App\Actions\Episodes\SaveEpisodeScriptAction;
use App\Actions\Shots\UpdateShotDraftAction;
use App\Data\Episodes\EpisodeScriptData;
use App\Data\Episodes\SaveEpisodeScriptData;
use App\Data\Episodes\ShotData;
use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\CompileRequest;
use App\Mcp\Tools\GetMetrics;
use App\Mcp\Tools\GetShot;
use App\Mcp\Tools\PreflightShot;
use App\Mcp\Tools\UpdateShotDraft;
use App\Models\EpisodeAssembly;
use App\Models\Prompt;
use App\Models\Shot;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

use function Tests\Support\episodeHttpFixture;
use function Tests\Support\serialReferenceMedia;

test('чтение плана ограничено проектом процесса и сериалом запроса', function (): void {
    $shot = Shot::factory()->create();
    $other = Shot::factory()->create();
    $third = Shot::factory()->create();
    $series = $third->scene()->firstOrFail()->episodeRevision()->firstOrFail()->episode()->firstOrFail()->series()->firstOrFail();
    $series->update(['specification' => ['visual_style' => 'Paper cutouts']]);

    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $third->id];
    config(['production.mcp_read_project_id' => null]);

    PosterServer::tool(GetShot::class, $args)->assertHasErrors(['project_access_denied']);

    config(['production.mcp_read_project_id' => $series->project_id]);

    PosterServer::tool(GetShot::class, $args)
        ->assertOk()
        ->assertStructuredContentPath('action', $third->action);
    PosterServer::tool(GetShot::class, [...$args, 'shot_id' => $shot->id])->assertHasErrors(['shot_not_found']);
    PosterServer::tool(GetShot::class, [...$args, 'series_id' => $other->scene()->firstOrFail()->episodeRevision()->firstOrFail()->episode()->firstOrFail()->series_id])->assertHasErrors(['shot_not_found']);
    PosterServer::tool(GetShot::class, [...$args, 'project_id' => $shot->scene()->firstOrFail()->episodeRevision()->firstOrFail()->episode()->firstOrFail()->series()->firstOrFail()->project_id])->assertHasErrors(['project_access_denied']);
    PosterServer::tool(GetShot::class, [...$args, 'shot_id' => -1])->assertHasErrors(['invalid_arguments']);
});

test('связывает историю плана через две правки и перестановку', function (): void {
    $ctx = episodeHttpFixture();
    $episode = $ctx['episode']->refresh();
    $series = $episode->series()->firstOrFail();
    $original = $ctx['shot'];
    $original->update(['plan_type' => 'Средний план', 'dialogue' => [[
        'character_id' => $ctx['revision']->characterRevisions()->firstOrFail()->character_id, 'text' => 'Стой.', 'start_ms' => 0, 'end_ms' => 800,
    ]]]);
    $script = EpisodeScriptData::fromRevision($ctx['revision']);
    $copy = $script->scenes[0]->shots[0]->toArray();
    $script->scenes[0]->shots[] = ShotData::from([...$copy, 'action' => 'Другой план.', 'previous_shot_id' => null]);
    $script->scenes[0]->shots = array_reverse($script->scenes[0]->shots);
    $draft = app(SaveEpisodeScriptAction::class)->run($episode, new SaveEpisodeScriptData($script, $episode->lock_version));
    $scene = $draft->scenes()->firstOrFail();
    $moved = $scene->shots()->where('position', 2)->firstOrFail();
    $oldTake = Prompt::factory()->for($series->project()->firstOrFail())->for($original)->create(['take_number' => 1, 'generated' => true]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id];
    config(['production.mcp_read_project_id' => $series->project_id]);

    $next = app(UpdateShotDraftAction::class)->run($moved, $episode->refresh()->lock_version, ['action' => 'Исправленное действие.', 'plan_type' => 'Деталь', 'dialogue' => []]);
    $last = $next->scenes()->firstOrFail()->shots()->where('position', 2)->firstOrFail();

    PosterServer::tool(GetShot::class, [...$args, 'shot_id' => $last->id])
        ->assertStructuredContentPath('origin_shot_id', $original->id)
        ->assertStructuredContentCount(3, 'revision_history')
        ->assertStructuredContentPath('revision_history.0.takes', 1)
        ->assertStructuredContentPath('revision_history.1.shot_id', $moved->id);
    PosterServer::tool(GetShot::class, [...$args, 'shot_id' => $original->id])
        ->assertStructuredContentCount(1, 'revision_history');

    $selected = Prompt::factory()->for($series->project()->firstOrFail())->for($last)->create(['take_number' => 1, 'generated' => true]);
    $assembly = EpisodeAssembly::factory()->for($next)->ready()->create(['accepted_at' => now(), 'manifest' => ['shots' => [[
        'shot_id' => $last->id, 'prompt_id' => $selected->id, 'trim_start_ms' => 0, 'trim_end_ms' => 500,
    ]]]]);
    $episode->update(['accepted_assembly_id' => $assembly->id]);

    PosterServer::tool(GetMetrics::class, [...$args, 'revision_id' => $next->id])
        ->assertStructuredContentPath('metrics.first_pass_yield', 1)
        ->assertStructuredContentPath('lineage_metrics.completed_first_attempts', 1)
        ->assertStructuredContentPath('lineage_metrics.first_pass_yield', 0)
        ->assertStructuredContentPath('model_lab.1.variants.0.take_ids.0', $selected->id)
        ->assertStructuredContentPath('model_lab.1.variants.1.take_ids.0', $oldTake->id)
        ->assertStructuredContentPath('model_lab.1.variants.0.plan_type', 'Деталь')
        ->assertStructuredContentPath('model_lab.1.variants.0.dialogue_lines', 0)
        ->assertStructuredContentPath('model_lab.1.variants.1.plan_type', 'Средний план')
        ->assertStructuredContentPath('model_lab.1.variants.1.dialogue_lines', 1)
        ->assertStructuredContentPath('model_lab.1.variants.1.revision_id', $ctx['revision']->id)
        ->assertStructuredContentCount(0, 'model_lab.0.variants');
    PosterServer::tool(GetMetrics::class, [...$args, 'revision_id' => $ctx['revision']->id])
        ->assertStructuredContentCount(1, 'model_lab.0.variants')
        ->assertStructuredContentPath('model_lab.0.variants.0.take_ids.0', $oldTake->id);
    $assembly->update(['manifest' => ['shots' => [[
        'shot_id' => $last->id, 'prompt_id' => $oldTake->id, 'trim_start_ms' => 0, 'trim_end_ms' => 500,
    ]]]]);
    PosterServer::tool(GetMetrics::class, [...$args, 'revision_id' => $next->id])
        ->assertStructuredContentPath('metrics.approved_seconds', 0.5)
        ->assertStructuredContentPath('metrics.uses_earlier_revision', true)
        ->assertStructuredContentPath('metrics.attributable_cost_per_approved_second', null)
        ->assertStructuredContentPath('lineage_metrics.first_pass_yield', 1);
    $otherPlan = $next->scenes()->firstOrFail()->shots()->where('position', 1)->firstOrFail();
    Prompt::factory()->for($series->project()->firstOrFail())->for($otherPlan)->create(['take_number' => 2, 'generated' => true]);

    PosterServer::tool(GetMetrics::class, [...$args, 'revision_id' => $next->id])
        ->assertStructuredContentPath('metrics.missing_first_histories', 1)
        ->assertStructuredContentPath('metrics.completed_first_attempts', 1)
        ->assertStructuredContentPath('metrics.first_pass_yield', null)
        ->assertStructuredContentPath('lineage_metrics.missing_first_histories', 1)
        ->assertStructuredContentPath('lineage_metrics.first_pass_yield', null);
    $foreign = episodeHttpFixture();
    $cross = EpisodeScriptData::fromRevision($next);
    $cross->scenes[0]->shots[0]->previous_shot_id = $foreign['shot']->id;
    expect(fn() => app(SaveEpisodeScriptAction::class)->run($episode, new SaveEpisodeScriptData($cross, $episode->refresh()->lock_version)))
        ->toThrow(ValidationException::class);
    expect($episode->refresh()->current_revision_id)->toBe($next->id);
});

test('закрепляет драматургическую цель и ограничения в новой редакции запроса', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $episode = $ctx['episode']->refresh();
    $series = $episode->series()->firstOrFail();
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    $purpose = 'Show hesitation before she hands over the key.';
    $constraint = 'Keep both hands in frame.';
    config(['production.mcp_read_project_id' => $series->project_id, 'production.mcp_draft_enabled' => true, 'services.video.provider' => 'seedance']);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $ctx['shot']->id];
    $patch = ['title' => 'The handoff', 'plan_type' => 'medium', 'direction' => ['opening_frame' => 'The key rests on the table.', 'dramatic_purpose' => $purpose, 'constraints' => $constraint]];

    PosterServer::tool(UpdateShotDraft::class, [...$args, 'expected_version' => $episode->lock_version,
        'patch' => ['direction' => ['dramatic_purpose' => str_repeat('x', 1501)]]])
        ->assertHasErrors();
    expect($episode->refresh()->current_revision_id)->toBe($ctx['revision']->id);

    PosterServer::tool(UpdateShotDraft::class, [...$args, 'expected_version' => $episode->lock_version, 'patch' => $patch])
        ->assertOk();
    $draft = $episode->refresh()->currentRevision()->firstOrFail()->scenes()->firstOrFail()->shots()->firstOrFail();
    $draftArgs = [...$args, 'shot_id' => $draft->id];

    PosterServer::tool(GetShot::class, $draftArgs)
        ->assertStructuredContentPath('title', 'The handoff')
        ->assertStructuredContentPath('plan_type', 'medium')
        ->assertStructuredContentPath('source_time_ms', 0)
        ->assertStructuredContentPath('camera.direction.dramatic_purpose', $purpose)
        ->assertStructuredContentPath('camera.direction.constraints', $constraint);
    PosterServer::tool(CompileRequest::class, $draftArgs)
        ->assertStructuredContentPath('payload.content.0.text', static fn(string $prompt): bool => str_contains($prompt, $purpose) && str_contains($prompt, $constraint));
    app(ApproveEpisodeScriptAction::class)->run($episode->currentRevision()->firstOrFail(), $ctx['user']);

    PosterServer::tool(PreflightShot::class, $draftArgs)
        ->assertStructuredContentPath('image_prompt', static fn(string $prompt): bool => str_contains($prompt, 'The key rests on the table.') && str_contains($prompt, $purpose) && str_contains($prompt, $constraint))
        ->assertStructuredContentPath('ready', true);
    expect($ctx['shot']->refresh()->direction()?->dramatic_purpose)->toBeNull();
    Http::assertNothingSent();
});

test('передаёт постановку отражения в стартовый кадр и запрос видео', function (string $action, ?string $reflection, bool $expected): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture(specification: ['video_model' => 'seedance-2.5-flash', 'video_resolution' => '480p']);
    $episode = $ctx['episode']->refresh();
    $series = $episode->series()->firstOrFail();
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    config(['production.mcp_read_project_id' => $series->project_id, 'production.mcp_draft_enabled' => true]);
    $scope = ['project_id' => $series->project_id, 'series_id' => $series->id];
    $direction = $reflection === null ? [] : ['reflection' => $reflection];

    PosterServer::tool(UpdateShotDraft::class, [...$scope, 'shot_id' => $ctx['shot']->id, 'expected_version' => $episode->lock_version, 'patch' => ['action' => $action, 'direction' => $direction]])
        ->assertOk();
    $revision = $episode->refresh()->currentRevision()->firstOrFail();
    app(ApproveEpisodeScriptAction::class)->run($revision, $ctx['user']);
    $args = [...$scope, 'shot_id' => $revision->scenes()->sole()->shots()->sole()->id];

    PosterServer::tool(CompileRequest::class, $args)
        ->assertStructuredContentPath('payload.prompt', static fn(string $prompt): bool => str_contains($prompt, 'Reflection continuity:') === $expected
            && (! $expected || str_contains($prompt, 'preserve its scripted divergence and cue'))
            && ($reflection === null || str_contains($prompt, $reflection)) && str_contains($prompt, $action));
    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('image_prompt', static fn(string $prompt): bool => str_contains($prompt, 'Reflection at the opening instant:') === $expected
            && ($reflection === null || str_contains($prompt, $reflection)));
})->with([
    'читаемый жест' => ['She touches her cheek.', 'Keep the passenger and her fingertips visible in the window. Her reflected mouth stays closed while the guard speaks.', true],
    'старая постановка' => ['Her reflection in the brass plate copies the gesture.', null, true],
    'самостоятельный двойник' => ['The passenger stops.', 'The double in the window raises its hand only after the passenger stops.', true],
    'исторический независимый двойник' => ['His reflection in the glass raises a gloved hand after he touches the glass.', null, true],
    'переносное значение' => ['Her reflection on the journey comes to an end.', null, false],
    'сцена без отражения' => ['The passenger opens the gate.', null, false],
]);

test('наследует место и время сцены с учётом постановки плана', function (array $direction, string $location, string $time, string $stale): void {
    Storage::fake('local');
    $context = episodeHttpFixture(specification: ['video_model' => 'seedance-2.5-flash', 'video_resolution' => '480p']);
    $episode = $context['episode']->refresh();
    $series = $episode->series()->firstOrFail();
    serialReferenceMedia($context['revision']->characterRevisions()->firstOrFail());
    $context['scene']->update(['setting' => ['location' => 'Old platform', 'time' => 'Before sunrise']]);
    config(['production.mcp_read_project_id' => $series->project_id, 'production.mcp_draft_enabled' => true]);
    $scope = ['project_id' => $series->project_id, 'series_id' => $series->id];

    PosterServer::tool(UpdateShotDraft::class, [...$scope, 'shot_id' => $context['shot']->id, 'expected_version' => $episode->lock_version, 'patch' => ['direction' => $direction]])
        ->assertOk();
    $revision = $episode->refresh()->currentRevision()->firstOrFail();
    app(ApproveEpisodeScriptAction::class)->run($revision, $context['user']);
    $args = [...$scope, 'shot_id' => $revision->scenes()->sole()->shots()->sole()->id];
    $correct = static fn(string $prompt): bool => str_contains($prompt, $location) && str_contains($prompt, $time) && ! str_contains($prompt, $stale);

    PosterServer::tool(CompileRequest::class, $args)
        ->assertStructuredContentPath('payload.prompt', $correct);
    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('image_prompt', $correct);
    expect($context['scene']->refresh()->setting)->toBe(['location' => 'Old platform', 'time' => 'Before sunrise']);
    expect($context['shot']->refresh()->direction()?->location)->toBeNull();
    Http::assertNothingSent();
})->with([
    'после переезда' => [['location' => 'Inside the carriage', 'opening_frame' => 'A passenger adjusts her collar.'], 'Inside the carriage', 'Before sunrise', 'Old platform'],
    'спустя сутки' => [['time' => 'Following evening'], 'Old platform', 'Following evening', 'Before sunrise'],
]);

test('сохраняет режим монтажа только в выбранном сериале', function (): void {
    Storage::fake('local');
    $contexts = [];

    foreach (['Woodcut documentary', 'Clay animation', 'Paper-cut science demonstration'] as $style) {
        $contexts[] = $ctx = episodeHttpFixture(specification: ['visual_style' => $style]);
        serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    }

    foreach ([true, false, null] as $required) {
        $episode = $contexts[2]['episode']->refresh();
        $series = $episode->series()->firstOrFail();
        $scope = ['project_id' => $series->project_id, 'series_id' => $series->id];
        config(['production.mcp_read_project_id' => $series->project_id, 'production.mcp_draft_enabled' => true, 'services.video.provider' => 'seedance']);
        $shot = $episode->currentRevision()->sole()->scenes()->sole()->shots()->sole();

        PosterServer::tool(UpdateShotDraft::class, [...$scope, 'shot_id' => $shot->id, 'expected_version' => $episode->lock_version,
            'patch' => ['action' => 'A paper seed unfolds into a tree.', 'direction' => ['continuous_take' => $required]]])->assertOk();
        $draft = $episode->refresh()->currentRevision()->sole()->scenes()->sole()->shots()->sole();
        $args = [...$scope, 'shot_id' => $draft->id];
        expect($draft->direction()?->continuous_take)->toBe($required);
        expect(array_key_exists('continuous_take', (array) $draft->camera['direction']))->toBe($required !== null);

        PosterServer::tool(CompileRequest::class, $args)
            ->assertStructuredContentPath('payload.content.0.text', static fn(string $text): bool => str_contains($text, 'Paper-cut science demonstration')
                && str_contains($text, 'One continuous take') === ($required === true) && str_contains($text, 'Cuts are allowed') === ($required === false));
    }
    expect($contexts[0]['shot']->refresh()->direction()?->continuous_take)->toBeNull()
        ->and($contexts[1]['shot']->refresh()->direction()?->continuous_take)->toBeNull();
    Http::assertNothingSent();
});
