<?php

declare(strict_types=1);

use App\Data\Shots\RecognizedWordData;
use App\Data\Shots\TakeTranscriptData;
use App\Tasks\Shots\CompareDialogueTiming;

test('сверяет обе границы произнесённой фразы в полном дубле', function (): void {
    $sha = str_repeat('a', 64);
    $dialogue = [
        ['start_ms' => 500, 'end_ms' => 1000, 'text' => 'Il pleut !'],
        ['start_ms' => 3000, 'end_ms' => 3800, 'text' => 'Pas ici.'],
    ];
    $transcript = new TakeTranscriptData($sha, [
        new RecognizedWordData('il', 1450, 1600, 0.92), new RecognizedWordData('pleut.', 1600, 2000, 0.95),
        new RecognizedWordData('Pas', 2900, 3400, 0.93), new RecognizedWordData('ici !', 3500, 3800, 0.94),
    ]);

    $actual = (new CompareDialogueTiming())->run($dialogue, $transcript, 5000, $sha);

    expect($actual[0])->toMatchArray(['status' => 'outside_window', 'start_delta_ms' => 950, 'end_delta_ms' => 1000])
        ->and($actual[1])->toMatchArray(['status' => 'within_tolerance', 'start_delta_ms' => -100, 'end_delta_ms' => 0]);
});

test('оставляет неопределённую или обрезанную фразу без измерения', function (string $sample, int $start, int $end, float $probability, bool $repeatScript): void {
    $sha = str_repeat('b', 64);
    $dialogue = [['start_ms' => 100, 'end_ms' => 400, 'text' => 'Открой дверь.']];

    if ($repeatScript) {
        $dialogue[] = ['start_ms' => 1200, 'end_ms' => 1800, 'text' => 'Открой дверь!'];
    }
    $words = [];

    foreach (explode(' ', $sample) as $index => $token) {
        $words[] = new RecognizedWordData($token, $start + 100 * $index, $start + 100 * $index + 90, $probability);
    }
    $last = array_key_last($words);
    $words[$last] = new RecognizedWordData($words[$last]->text, $words[$last]->start_ms, $end, $probability);

    $actual = (new CompareDialogueTiming())->run($dialogue, new TakeTranscriptData($sha, $words), 2000, $sha);

    foreach ($actual as $line) {
        expect($line)->toMatchArray(['status' => 'inconclusive', 'observed_start_ms' => null, 'observed_end_ms' => null]);
    }
})->with([
    'два произнесения' => ['Открой дверь Открой дверь', 100, 800, 1.0, false],
    'одно произнесение для двух реплик' => ['Открой дверь', 100, 800, 1.0, true],
    'пропущено слово' => ['дверь', 100, 800, 1.0, false],
    'распознано неуверенно' => ['Открой дверь', 100, 800, 0.49, false],
    'левый край' => ['Открой дверь', 0, 800, 1.0, false],
    'правый край' => ['Открой дверь', 100, 2000, 1.0, false],
]);

test('помечает только уверенный внеплановый повтор в расшифровке', function (array $phrases, array $spoken, int $count): void {
    $sha = str_repeat('a', 64);
    $dialogue = [];

    foreach ($phrases as $index => $text) {
        $dialogue[] = ['text' => $text, 'start_ms' => 1500 * $index, 'end_ms' => 1500 * $index + 1200];
    }
    $words = [];

    /** @var list<array{string, float}> $spoken */
    foreach ($spoken as $i => [$text, $probability]) {
        $words[] = new RecognizedWordData($text, 100 + 200 * $i, 250 + 200 * $i, $probability);
    }
    $transcript = new TakeTranscriptData($sha, $words);
    $compare = new CompareDialogueTiming();
    $timing = $compare->run($dialogue, $transcript, 4000, $sha);

    $actual = $compare->trailingRepetitions($dialogue, $transcript, $timing, 4000);

    expect($actual)->toHaveCount($count);

    if ($count > 0) {
        expect($actual[0])->toBe(['after_line' => 1, 'word' => 'HALT', 'start_ms' => 500, 'end_ms' => 650, 'probability' => 0.88])
            ->and($timing[0]['observed_end_ms'])->toBe(450);
    }
})->with([
    'лишнее слово' => [['Now halt!'], [['Now', 1], ['halt.', 1], ['HALT!', .88]], 1],
    'лишнее слово перед следующей репликой' => [['Now halt!', 'Ready?'], [['Now', 1], ['halt.', 1], ['HALT!', .88], ['Ready', 1]], 1],
    'сам повтор не уверен' => [['Now halt!'], [['Now', 1], ['halt.', 1], ['HALT!', .65]], 0],
    'предыдущее слово не уверено' => [['Now halt!'], [['Now', 1], ['halt.', .6], ['HALT!', .91]], 0],
    'повтор предусмотрен фразой' => [['Now halt, halt!'], [['Now', 1], ['halt.', 1], ['HALT!', .88]], 0],
    'слово открывает соседнюю реплику' => [['Now halt!', 'Halt here.'], [['Now', 1], ['halt.', 1], ['HALT!', .88], ['here', 1]], 0],
    'соседняя реплика распознана частично' => [['Now halt!', 'Halt here.'], [['Now', 1], ['halt.', 1], ['HALT!', .88]], 0],
    'через другое слово' => [['Now halt!'], [['Now', 1], ['halt.', 1], ['again', .95], ['HALT!', .88]], 0],
]);
