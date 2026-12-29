<?php

declare(strict_types=1);

use App\Enums\EpisodeValidity;
use App\Enums\ProjectContentMode;
use App\Models\Episode;
use App\Models\EpisodeAssembly;
use App\Models\EpisodeRevision;
use App\Models\Project;
use App\Models\Prompt;
use App\Models\Series;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Tests\Support\serialOperator;
use function Tests\Support\workspaceOwner;

test('список сериалов ограничен страницей и показывает счётчики', function (): void {
    Series::factory()->recycle(workspaceOwner())->count(21)->create();

    actingAs(serialOperator())
        ->get(route('series.index'))
        ->assertOk()
        ->assertInertia(fn(Assert $page): Assert => $page
            ->component('Series/Index')
            ->has('series.data', 20)
            ->where('series.meta.total', 21)
            ->where('series.data.0.characters_count', 0));
});

test('список проверяет номер страницы', function (): void {
    actingAs(serialOperator())
        ->getJson(route('series.index', ['page' => 0]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('page');
});

test('гость не видит библиотеку сериалов', function (): void {
    get(route('series.index'))->assertRedirect(route('login'));
});

test('неподтверждённый пользователь не видит сериалы', function (): void {
    actingAs(User::factory()->unverified()->create())
        ->get(route('series.index'))
        ->assertRedirect(route('verification.notice'));
});

test('подтверждённый посторонний пользователь не читает сериалы', function (): void {
    config(['services.admin.email' => 'operator@example.test', 'horizon.allowed_emails' => []]);

    actingAs(User::factory()->create(['email' => 'reader@example.test']))
        ->get(route('series.index'))
        ->assertInertia(fn(Assert $page): Assert => $page->where('series.meta.total', 0));
});

test('число запросов списка не растёт с количеством сериалов', function (): void {
    $owner = workspaceOwner();
    actingAs(serialOperator());
    Series::factory()->recycle($owner)->create();

    $countQueries = static function (int $total): int {
        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            get(route('series.index'))
                ->assertOk()
                ->assertInertia(fn(Assert $page): Assert => $page->has('series.data', $total));

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    };

    $single = $countQueries(1);
    Series::factory()->recycle($owner)->count(9)->create();

    expect($countQueries(10))->toBeLessThanOrEqual($single);
});

test('фильтры каталога сохраняют владение и отделяют активные сериалы', function (): void {
    $owner = User::factory()->create();
    $active = Project::factory()->create(['owner_id' => $owner->id, 'is_active' => true]);
    $paused = Project::factory()->create(['owner_id' => $owner->id, 'is_active' => false]);
    $recent = Series::factory()->for($active)->create(['created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    $older = Series::factory()->for($active)->create(['created_at' => now()->subDays(2), 'updated_at' => now()]);
    Series::factory()->for($active)->create(['archived_at' => now()]);
    Series::factory()->for($paused)->create();
    Series::factory()->create();
    $episode = Episode::factory()->for($recent)->create();
    $revision = EpisodeRevision::factory()->for($episode)->create();
    $assembly = EpisodeAssembly::factory()->for($revision, 'episodeRevision')->create();
    $episode->update(['accepted_assembly_id' => $assembly->id]);

    actingAs($owner)
        ->get(route('series.index', ['active' => 1, 'updated' => 1]))
        ->assertOk()
        ->assertInertia(fn(Assert $page): Assert => $page
            ->where('filters.active', true)
            ->missing('filters.updated')
            ->where('series.meta.total', 2)
            ->where('series.data.0.id', $recent->id)
            ->where('series.data.0.accepted_episodes_count', 1)
            ->where('series.data.1.id', $older->id));

    get(route('series.index'))
        ->assertInertia(fn(Assert $page): Assert => $page->where('series.meta.total', 4));
});

test('готовность учитывает лимит и проверку серий до пагинации', function (): void {
    $owner = workspaceOwner();
    $series = Series::factory()->recycle($owner)->create(['episode_limit' => 2]);
    $episode = Episode::factory()->for($series)->create(['number' => 2]);
    $revision = EpisodeRevision::factory()->for($episode)->create();
    $assembly = EpisodeAssembly::factory()->for($revision, 'episodeRevision')->create();
    $episode->update(['accepted_assembly_id' => $assembly->id]);
    Series::factory()->recycle($owner)->count(20)->create(['created_at' => now()->addMinute()]);

    actingAs(serialOperator());
    $ready = route('series.index', ['state' => 'ready']);
    get($ready)->assertInertia(fn(Assert $page): Assert => $page->where('series.meta.total', 0));
    $series->update(['episode_limit' => 1]);
    get($ready)->assertInertia(fn(Assert $page): Assert => $page
        ->where('filters.state', 'ready')
        ->where('series.meta.total', 1)
        ->where('series.data.0.id', $series->id)
        ->where('series.data.0.episode_states', ['ready']));
    get(route('series.index', ['state' => 'work']))
        ->assertInertia(fn(Assert $page): Assert => $page->where('series.meta.total', 20));

    $episode->update(['validity' => EpisodeValidity::REQUIRES_REVIEW]);
    Episode::factory()->for($series)->create(['number' => 1]);
    get($ready)->assertInertia(fn(Assert $page): Assert => $page->where('series.meta.total', 0));
    get(route('series.index', ['state' => 'work', 'page' => 2]))
        ->assertInertia(fn(Assert $page): Assert => $page
            ->where('series.data.0.accepted_episodes_count', 0)
            ->where('series.data.0.episode_states', ['plan', 'check']));
    actingAs(serialOperator())->getJson(route('series.index', ['state' => 'failed']))->assertJsonValidationErrors('state');
});

test('архив отражает короткие проекты владельца без копирования и без материалов сериалов или клипов', function (): void {
    Storage::fake('local');
    $owner = workspaceOwner();
    $withSeries = Project::factory()->recycle($owner)->create();
    Series::factory()->for($withSeries)->create(['archived_at' => now()]);
    Prompt::factory()->for($withSeries)->create();
    Prompt::factory()->for(Project::factory()->recycle($owner)->create(['content_mode' => ProjectContentMode::SERIES]))->create();
    Prompt::factory()->for(Project::factory()->recycle($owner)->create(['clipping_workspace' => Project::OPUS_CLIP_WORKSPACE]))->create();
    Prompt::factory()->create(['prompt' => 'Foreign archive video']);

    actingAs($owner)->get(route('series.index'))->assertOk()
        ->assertInertia(fn(Assert $page): Assert => $page->where('archiveCount', 0));
    get(route('series.archive.index'))->assertOk()
        ->assertInertia(fn(Assert $page): Assert => $page->where('prompts.meta.total', 0));

    $projects = Project::factory()->count(6)->recycle($owner)->create();
    $projects->firstOrFail()->forceFill(['archived_at' => now()])->save();

    foreach ($projects as $project) {
        Prompt::factory()->count(14)->for($project)->create(['created_at' => now()->subDay()]);
    }
    $short = $projects->firstOrFail();
    $latest = $short->prompts()->firstOrFail();
    $latest->forceFill(['generated' => true, 'created_at' => now()])->save();
    $file = $latest->addMediaFromString('video')->usingFileName('short.mp4')->toMediaCollection('default', 'local');
    get(route('series.index'))->assertOk()
        ->assertInertia(fn(Assert $page): Assert => $page->where('archiveCount', 84)->where('series.meta.total', 1));
    get(route('series.archive.index'))->assertOk()->assertDontSee('Foreign archive video')
        ->assertInertia(fn(Assert $page): Assert => $page
            ->component('Series/Archive')
            ->where('prompts.meta.total', 84)
            ->where('prompts.meta.per_page', 24)
            ->has('prompts.data', 24)
            ->where('prompts.data.0.id', $latest->id)
            ->where('prompts.data.0.project', $short->name)
            ->where('prompts.data.0.url', route('prompts.media', ['prompt' => $latest, 'media' => $file])));
    $expected = Prompt::query()->whereIn('project_id', $projects->modelKeys())->latest()->latest('id')->pluck('id')->all();

    foreach (array_chunk($expected, 24) as $index => $ids) {
        get(route('series.archive.index', ['page' => $index + 1]))->assertOk()
            ->assertInertia(fn(Assert $page): Assert => $page
                ->where('prompts.data', static fn(mixed $rows): bool => $rows instanceof Collection && $rows->pluck('id')->all() === $ids));
    }
    expect($latest->refresh()->project_id)->toBe($short->id);
});

test('архив требует авторизации, права управления сериалами и корректной страницы', function (): void {
    get(route('series.archive.index'))->assertRedirect(route('login'));
    actingAs(workspaceOwner())->getJson(route('series.archive.index', ['page' => 0]))->assertUnprocessable();
    Gate::define('manageSeries', static fn(User $user): bool => false);
    get(route('series.archive.index'))->assertForbidden();
});
