<?php

declare(strict_types=1);

use App\Enums\ProjectContentMode;
use App\Models\Channel;
use App\Models\OpusClip;
use App\Models\OpusSource;
use App\Models\ProductionRun;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Tests\Support\serialCharacterContext;
use function Tests\Support\serialOperator;
use function Tests\Support\workspaceOwner;

test('старые ссылки проекта открывают свой сериал и сохраняют только известные разделы', function (): void {
    $context = serialCharacterContext();
    $project = $context['project'];
    $project->update(['content_mode' => ProjectContentMode::SERIES]);
    $target = ['project' => $project, 'series' => $context['series']];

    actingAs(serialOperator())->get(route('projects.show', $project))->assertRedirectToRoute('series.show', $target);

    foreach (['production', 'materials'] as $section) {
        get(route('projects.show', ['project' => $project, 'section' => $section, 'page' => 33]))
            ->assertRedirectToRoute('series.show', $target + ['section' => $section]);
    }

    get(route('projects.show', ['project' => $project, 'section' => 'unknown']))->assertRedirectToRoute('series.show', $target);
    get(route('projects.show', ['project' => $project, 'section' => 'management']))->assertRedirectToRoute('projects.edit', $project);

    Gate::define('manageSeries', static fn(User $user): bool => false);
    get(route('projects.show', $project))->assertRedirectToRoute('prompts', ['project' => $project->id]);
});

test('читатель проекта не получает приватное рабочее пространство сериала', function (): void {
    $context = serialCharacterContext();
    serialOperator();
    ProductionRun::factory()->recycle(workspaceOwner())->for($context['project'])->for($context['series'])->create(['error_message' => 'Private production error']);

    actingAs(User::factory()->create())->get(route('projects.show', $context['project']))
        ->assertNotFound()->assertDontSee($context['character']->name)->assertDontSee('Private production error');
});

test('короткие ролики открывают генерации только своего проекта', function (): void {
    $project = Project::factory()->recycle(workspaceOwner())->create();

    actingAs(workspaceOwner())->get(route('projects.show', $project))
        ->assertRedirectToRoute('prompts', ['project' => $project->id]);

    $project->update(['content_mode' => ProjectContentMode::SERIES]);
    get(route('projects.show', $project))->assertRedirectToRoute('projects.edit', $project);
});

test('история проекта валидирует пагинацию', function (): void {
    $project = Project::factory()->recycle(workspaceOwner())->create();

    actingAs(workspaceOwner())
        ->getJson(route('projects.show', ['project' => $project->id, 'perPage' => 101]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('perPage');
});

test('несуществующий проект возвращает 404', function (): void {
    actingAs(workspaceOwner())->get(route('projects.show', 99999))->assertNotFound();
});

test('гость не видит проект', function (): void {
    $project = Project::factory()->recycle(workspaceOwner())->create();

    get(route('projects.show', $project))->assertRedirect(route('login'));
});

test('неподтверждённый пользователь не видит проект', function (): void {
    $project = Project::factory()->recycle(workspaceOwner())->create();

    actingAs(User::factory()->unverified()->create())
        ->get(route('projects.show', $project))
        ->assertRedirect(route('verification.notice'));
});

test('оператор видит игровые клипы только в их проекте', function (): void {
    $project = Project::factory()->recycle(workspaceOwner())->create(['clipping_workspace' => Project::OPUS_CLIP_WORKSPACE]);
    $channel = Channel::factory()->recycle(workspaceOwner())->for($project)->create([
        'client_secret' => 'private-channel-secret',
        'credentials' => ['access_token' => 'private-access-token'],
    ]);
    $source = OpusSource::factory()->for($project)->create(['game' => 'GTA 6']);
    OpusClip::factory()->for($source, 'source')->create(['title' => 'Game clip']);
    OpusClip::factory()->create(['title' => 'Foreign clip']);

    actingAs(serialOperator())->get(route('projects.show', $project))
        ->assertDontSee('private-channel-secret')->assertDontSee('private-access-token')
        ->assertInertia(fn(Assert $page): Assert => $page->component('Projects/Show')
            ->where('project.channels.0.id', $channel->id)
            ->missing('prompts')->missing('series')->has('opusClips.data', 1)
            ->where('opusClips.data.0.title', 'Game clip')->where('opusClips.data.0.game', 'GTA 6'));

    Gate::define('manageChannels', static fn(User $user): bool => false);
    get(route('projects.show', $project))->assertForbidden();
    actingAs(User::factory()->create())->get(route('projects.show', $project))->assertNotFound();
});

test('карточка Opus показывает только клипы своего исходника', function (): void {
    $workspace = Project::factory()->recycle(workspaceOwner())->create(['clipping_workspace' => Project::OPUS_CLIP_WORKSPACE]);
    $source = OpusSource::factory()->for($workspace)->create();
    $other = OpusSource::factory()->for($workspace)->create();
    $card = Project::factory()->recycle(workspaceOwner())->create(['opus_source_id' => $source->id]);
    OpusClip::factory()->for($source, 'source')->create(['title' => 'Own']);
    OpusClip::factory()->for($other, 'source')->create(['title' => 'Sibling']);

    actingAs(serialOperator())->get(route('projects.show', $card))
        ->assertInertia(fn(Assert $page): Assert => $page->has('opusClips.data', 1)
            ->where('opusClips.data.0.title', 'Own')->where('project.can_delete', false));

    get(route('projects.show', $workspace))
        ->assertInertia(fn(Assert $page): Assert => $page->has('opusClips.data', 2));
});

test('старая ссылка на недельный отчёт открывает клипы по дате добавления', function (): void {
    $owner = workspaceOwner();
    $workspace = Project::factory()->create(['owner_id' => $owner->id, 'clipping_workspace' => Project::OPUS_CLIP_WORKSPACE]);
    $source = OpusSource::factory()->for($workspace)->create();
    $card = Project::factory()->create(['owner_id' => $owner->id, 'opus_source_id' => $source->id]);
    $recent = OpusClip::factory()->for($source, 'source')->create(['created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    OpusClip::factory()->for($source, 'source')->create(['created_at' => now()->subDays(3), 'updated_at' => now()]);
    $url = route('projects.show', ['project' => $card, 'week' => '2025-11-20', 'updated' => 1]);

    actingAs($owner)->get($url)
        ->assertInertia(fn(Assert $page): Assert => $page
            ->missing('clipWeek')
            ->has('opusClips.data', 2)
            ->where('opusClips.data.0.id', $recent->id));

    actingAs(User::factory()->create())->get($url)->assertNotFound();
});

test('активные клипы включают только записи с публикациями выбранного проекта', function (): void {
    $owner = workspaceOwner();
    $workspace = Project::factory()->create(['owner_id' => $owner->id, 'clipping_workspace' => Project::OPUS_CLIP_WORKSPACE]);
    $source = OpusSource::factory()->for($workspace)->create();
    $post = ['platform' => 'youtube', 'url' => 'https://youtu.be/test', 'status' => 'published', 'publish_at' => null];
    $published = OpusClip::factory()->for($source, 'source')->create(['publications' => [$post]]);
    OpusClip::factory()->for($source, 'source')->create(['publications' => []]);
    OpusClip::factory()->create(['publications' => [$post]]);

    actingAs($owner)
        ->get(route('projects.show', ['project' => $workspace, 'perPage' => 1, 'active' => 1]))
        ->assertOk()
        ->assertInertia(fn(Assert $page): Assert => $page
            ->where('filters.active', true)
            ->where('opusClips.meta.total', 1)
            ->where('opusClips.data.0.id', $published->id));

    get(route('projects.show', ['project' => $workspace, 'active' => 0]))
        ->assertInertia(fn(Assert $page): Assert => $page->where('opusClips.meta.total', 2));
});
