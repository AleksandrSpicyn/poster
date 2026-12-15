<?php

declare(strict_types=1);

namespace App\Classes\Story;

use App\Enums\ObservedActionState;
use App\Enums\ShotActionOrderStatus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Files\LocalImage;
use RuntimeException;

final class ShotActionOrder
{
    /** @param list<int> $times */
    public static function schema(JsonSchema $schema, array $times): ObjectType
    {
        return $schema->object([
            'instruction_quote' => $schema->string()->max(1000)->required(),
            'prerequisite' => $schema->string()->max(500)->required(),
            'response' => $schema->string()->max(500)->required(),
            'observations' => $schema->array()->max(count($times))->items($schema->object([
                'frame_ms' => $schema->integer()->enum($times)->required(),
                'prerequisite' => $schema->string()->enum(ObservedActionState::values())->required(),
                'response' => $schema->string()->enum(ObservedActionState::values())->required(),
                'evidence' => $schema->string()->max(1000)->required(),
            ])->withoutAdditionalProperties())->required(),
        ])->withoutAdditionalProperties()->nullable()->required();
    }

    /**
     * @param array<string,mixed> $intent
     * @param array<int,LocalImage> $samples Images indexed by playback position in milliseconds
     * @return array{instruction_quote:string,prerequisite:string,response:string,status:string,observations:list<array{frame_ms:int,prerequisite:string,response:string,evidence:string}>}|null
     */
    public static function report(mixed $order, array $intent, array $samples): ?array
    {
        if ($order === null) {
            return null;
        }

        $script = array_filter([$intent['constraints'] ?? null, $intent['video_prompt'] ?? null], is_string(...));

        if (! is_array($order) || ! self::text($quote = $order['instruction_quote'] ?? null, 1000)
            || ! array_any($script, static fn(string $text): bool => str_contains($text, $quote))
            || ! self::text($first = $order['prerequisite'] ?? null, 500) || ! self::text($second = $order['response'] ?? null, 500)
            || ! is_array($rows = $order['observations'] ?? null) || ! array_is_list($rows) || count($rows) > count($samples)) {
            throw ValidationException::withMessages(['inspection' => 'Порядок действий должен ссылаться на сохранённую постановку.']);
        }

        $observations = [];

        foreach ($rows as $row) {
            if (! is_array($row) || ! is_int($time = $row['frame_ms'] ?? null) || ! isset($samples[$time]) || isset($observations[$time])
                || ! is_string($prerequisite = $row['prerequisite'] ?? null) || ! ObservedActionState::has($prerequisite)
                || ! is_string($response = $row['response'] ?? null) || ! ObservedActionState::has($response)
                || ! self::text($evidence = $row['evidence'] ?? null, 1000)) {
                throw ValidationException::withMessages(['inspection' => 'Наблюдение должно относиться к одному из кадров дубля.']);
            }

            $observations[$time] = ['frame_ms' => $time, 'prerequisite' => $prerequisite, 'response' => $response, 'evidence' => $evidence];
        }

        ksort($observations);
        $beforeResponse = [];
        $statesByImage = [];
        $prerequisiteSeen = false;
        $responseSeen = false;
        $status = ShotActionOrderStatus::INSUFFICIENT_EVIDENCE;

        foreach ($observations as $time => $row) {
            $hash = hash_file('sha256', $samples[$time]->path) ?: throw new RuntimeException('Could not verify the sampled frame.');
            $prerequisite = ObservedActionState::from($row['prerequisite']);
            $response = ObservedActionState::from($row['response']);

            if (($prerequisiteSeen && $prerequisite === ObservedActionState::PENDING)
                || ($responseSeen && $response === ObservedActionState::PENDING)
                || (isset($statesByImage[$hash]) && $statesByImage[$hash] !== [$prerequisite, $response])) {
                // A reset or contradictory labels for one still cannot establish a single ordered gesture.
                $status = ShotActionOrderStatus::INSUFFICIENT_EVIDENCE;

                break;
            }

            $statesByImage[$hash] = [$prerequisite, $response];
            $prerequisiteSeen = $prerequisiteSeen || $prerequisite === ObservedActionState::ESTABLISHED;
            $responseSeen = $responseSeen || $response === ObservedActionState::ESTABLISHED;

            if ($response === ObservedActionState::ESTABLISHED && $prerequisite === ObservedActionState::PENDING) {
                $status = ShotActionOrderStatus::RESPONSE_BEFORE_PREREQUISITE;
            } elseif ($prerequisite === ObservedActionState::ESTABLISHED && $response === ObservedActionState::PENDING) {
                $beforeResponse[$hash] = true;
            } elseif ($response === ObservedActionState::ESTABLISHED && $beforeResponse !== []) {
                $status = ShotActionOrderStatus::OBSERVED_IN_ORDER;
            }
        }

        return ['instruction_quote' => $quote, 'prerequisite' => $first, 'response' => $second, 'status' => $status->value,
            'observations' => array_values($observations)];
    }

    /** @phpstan-assert-if-true non-empty-string $value */
    private static function text(mixed $value, int $max): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= $max;
    }
}
