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
