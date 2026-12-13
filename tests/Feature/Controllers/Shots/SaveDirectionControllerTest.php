<?php

declare(strict_types=1);

use function Pest\Laravel\actingAs;
use function Tests\Support\episodeHttpFixture;

test('сохранение постановки из рабочего места создаёт черновик с проверкой версии', function (): void {
    $ctx = episodeHttpFixture();
    $ctx['shot']->update(['camera' => ['description' => 'Общий план', 'direction' => ['review_frame' => true]]]);
    $episode = $ctx['episode']->refresh();
    $url = route('shots.direction.save', $ctx['params']);
    $patch = ['action' => 'Героиня застёгивает ремень.', 'camera' => 'Средний план', 'expected_version' => $episode->lock_version];

    actingAs($ctx['user'])->postJson($url, $patch)->assertOk();
    actingAs($ctx['user'])->postJson($url, $patch)->assertUnprocessable();
    $draft = $episode->refresh()->currentRevision()->firstOrFail();
    expect($draft->id)->not->toBe($ctx['revision']->id)
        ->and($draft->scenes()->firstOrFail()->shots()->firstOrFail()->action)->toBe($patch['action']);
});
