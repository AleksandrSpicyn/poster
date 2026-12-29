<?php

declare(strict_types=1);

use Illuminate\Support\Str;

use function Pest\Laravel\postJson;

test('удалённое чтение требует HTTPS и отдельный токен проекта', function (): void {
    $token = Str::random(48);
    config(['production.mcp_token_sha256' => hash('sha256', $token), 'production.mcp_read_project_id' => 12]);
    $request = ['jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 4, 'params' => [
        'name' => 'poster_list_series', 'arguments' => ['project_id' => 13],
    ]];
    $path = route('mcp.production', absolute: false);
    $url = 'https://localhost' . $path;

    postJson('http://localhost' . $path, $request)->assertNotFound();
    postJson($url, $request)->assertUnauthorized();
    postJson($url, $request, ['Authorization' => 'Bearer ' . $token])->assertOk()
        ->assertJsonPath('result.isError', true)->assertJsonPath('result.content.0.text', 'project_access_denied');
});

test('токен чтения сохраняет свои права при включённых изменениях проекта', function (): void {
    $reader = Str::random(48);
    $operator = Str::random(48);
    config(['production.mcp_read_token_sha256' => hash('sha256', $reader), 'production.mcp_token_sha256' => hash('sha256', $operator),
        'production.mcp_read_project_id' => 12, 'production.mcp_draft_enabled' => true, 'production.mcp_review_enabled' => true, 'production.mcp_submit_enabled' => true]);
    $url = 'https://localhost' . route('mcp.production', absolute: false);
    $headers = ['Authorization' => 'Bearer ' . $reader];
    $list = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
    $response = postJson($url, $list, $headers)->assertOk()->assertJsonMissingPath('result.nextCursor');
    $names = $response->collect('result.tools')->pluck('name')->all();

    expect($names)->toContain('poster_get_shot', 'poster_get_unknown_outcomes', 'poster_get_dashboard');

    foreach (['poster_update_shot_draft', 'poster_record_review', 'poster_submit_generation'] as $tool) {
        expect($names)->not->toContain($tool);
        $call = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => []]];
        postJson($url, $call, $headers)->assertBadRequest()->assertJsonPath('error.message', "Tool [$tool] not found.");
        postJson($url, $call, ['Authorization' => 'Bearer ' . $operator])->assertOk()->assertJsonPath('result.content.0.text', 'invalid_arguments');
    }

    config(['production.mcp_token_sha256' => null]);
    postJson($url, $list, $headers)->assertOk()->assertJsonCount(count($names), 'result.tools');
    postJson($url, $list, ['Authorization' => 'Bearer ' . $operator])->assertUnauthorized();
});
