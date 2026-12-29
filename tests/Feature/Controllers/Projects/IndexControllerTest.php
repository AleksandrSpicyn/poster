<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Gate;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Tests\Support\workspaceOwner;

test('старый список проектов ведёт в сериалы без передачи устаревших фильтров', function (): void {
    actingAs(workspaceOwner())->get(route('projects.index', ['info' => 42, 'archived' => 1]))
        ->assertRedirectToRoute('series.index');

    Gate::define('manageSeries', static fn(User $user): bool => false);
    get(route('projects.index'))->assertRedirectToRoute('prompts');
});

test('доступ к старой ссылке требует входа и подтверждённой почты', function (): void {
    get(route('projects.index'))->assertRedirectToRoute('login');
    actingAs(User::factory()->unverified()->create())->get(route('projects.index'))->assertRedirectToRoute('verification.notice');
});
