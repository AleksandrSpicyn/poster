<?php

declare(strict_types=1);

use App\Models\CharacterRevision;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Tests\Support\serialCharacterContext;
use function Tests\Support\serialOperator;
use function Tests\Support\serialReferenceMedia;

test('авторизованный пользователь читает приватный референс', function (): void {
    Storage::fake('local');
    $context = serialCharacterContext();
    $media = serialReferenceMedia($context['revision']);

    $response = actingAs(serialOperator())->get(route('characters.references.show', ['revision' => $context['revision'], 'media' => $media]));

    $response->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->hasCacheControlDirective('private'))->toBeTrue();
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
});

test('приватный референс недоступен гостю', function (): void {
    Storage::fake('local');
    $context = serialCharacterContext();
    $media = serialReferenceMedia($context['revision']);

    get(route('characters.references.show', ['revision' => $context['revision'], 'media' => $media]))->assertRedirect(route('login'));
});

test('референс скрыт под другой версией', function (): void {
    Storage::fake('local');
    $context = serialCharacterContext();
    $media = serialReferenceMedia($context['revision']);
    $other = CharacterRevision::factory()->create();

    actingAs(serialOperator())
        ->get(route('characters.references.show', ['revision' => $other, 'media' => $media]))
        ->assertNotFound();
});

test('подтверждённый посторонний пользователь не читает приватный референс', function (): void {
    Storage::fake('local');
    $context = serialCharacterContext();
    $media = serialReferenceMedia($context['revision']);
    config(['services.admin.email' => 'operator@example.test', 'horizon.allowed_emails' => []]);

    actingAs(User::factory()->create(['email' => 'reader@example.test']))
        ->get(route('characters.references.show', ['revision' => $context['revision'], 'media' => $media]))
        ->assertNotFound();
});

test('выдаёт приватный S3 референс только для своей версии и владельца', function (): void {
    Storage::fake('s3')->buildTemporaryUrlsUsing(fn(string $path): string => 'https://objects.example.test/' . $path . '?signature=fixture');
    ['revision' => $revision] = serialCharacterContext();
    $media = $revision->addMedia(base_path('tests/Fixtures/portrait.png'))
        ->preservingOriginal()
        ->toMediaCollection(CharacterRevision::REFERENCES, 's3');
    $url = route('characters.references.show', [$revision, $media]);
    $wrongVersion = CharacterRevision::factory()->create();

    get($url)->assertRedirect(route('login'));
    actingAs(User::factory()->create())->get($url)->assertNotFound();
    actingAs(serialOperator())->get(route('characters.references.show', [$wrongVersion, $media]))->assertNotFound();
    $response = get($url)->assertRedirect('https://objects.example.test/' . $media->getPathRelativeToRoot() . '?signature=fixture');
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
});
