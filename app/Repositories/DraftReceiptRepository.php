<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use UnexpectedValueException;

final readonly class DraftReceiptRepository
{
    /** @return array<string, mixed>|null */
    public function replay(int $owner, string $request, string $hash): ?array
    {
        $previous = DB::table('poster_draft_receipts')
            ->where('owner_id', $owner)->where('request_id', $request)->lockForUpdate()->first();

        if ($previous === null) {
            return null;
        }

        if ($previous->input_hash !== $hash) {
            throw ValidationException::withMessages(['request_id' => 'request_conflict']);
        }

        return $this->decode($previous->receipt);
    }

    /** @return array<string, mixed> */
    private function decode(mixed $value): array
    {
        if (! is_string($value)) {
            throw new UnexpectedValueException('Invalid draft receipt.');
        }

        /** @var array<string, mixed> $data */
        $data = json_decode($value, true, flags: JSON_THROW_ON_ERROR);

        return $data;
    }

    /** @param array<string, mixed> $receipt */
    public function record(int $owner, string $hash, array $receipt, ?string $script): void
    {
        DB::table('poster_draft_receipts')->insert([
            'owner_id' => $owner, 'project_id' => $receipt['project_id'], 'episode_id' => $receipt['episode_id'] ?? null,
            'request_id' => $receipt['request_id'], 'input_hash' => $hash, 'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR),
            'script_text' => $script, 'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed>|null */
    public function frameForShot(int $owner, int $project, int $episode, int $shot): ?array
    {
        $receipt = DB::table('poster_draft_receipts')
            ->where('owner_id', $owner)->where('project_id', $project)->where('episode_id', $episode)
            ->where('receipt->shot_id', $shot)->whereNotNull('receipt->frame_media_id')
            ->latest('id')->value('receipt');

        return $receipt === null ? null : $this->decode($receipt);
    }

    /** @return array{request_id: string,input_hash: string}|null */
    public function promptForRevision(int $owner, int $project, int $episode, int $revision, int $version): ?array
    {
        $row = DB::table('poster_draft_receipts')
            ->where('owner_id', $owner)->where('project_id', $project)->where('episode_id', $episode)
            ->where('receipt->kind', 'prompt')->where('receipt->revision_id', $revision)
            ->where('receipt->expected_version', $version)->first(['request_id', 'input_hash']);

        return $row === null || ! is_string($row->request_id) || ! is_string($row->input_hash) ? null : ['request_id' => $row->request_id, 'input_hash' => $row->input_hash];
    }

    /** @return array<string, mixed>|null */
    public function latestScript(int $project, int $episode): ?array
    {
        $draft = DB::table('poster_draft_receipts as d')->join('projects as p', 'p.id', '=', 'd.project_id')
            ->whereColumn('p.owner_id', 'd.owner_id')->where('d.project_id', $project)->where('d.episode_id', $episode)
            ->whereNotNull('d.script_text')->latest('d.id')->first(['d.receipt', 'd.script_text']);

        return $draft === null ? null : [...$this->decode($draft->receipt), 'text' => $draft->script_text];
    }
}
