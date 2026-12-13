<?php

declare(strict_types=1);

namespace App\Data\Shots;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

final class IssueVideoApprovalData extends Data
{
    public function __construct(
        #[Regex('/^[a-f0-9]{64}$/D')] public string $input_hash,
        #[Regex('/^[a-f0-9]{64}$/D')] public string $frame_sha256,
        #[Regex('/^[a-f0-9]{64}$/D')] public string $payload_hash,
        #[Min(1), Max(2147483647)] public int $max_usd_cents,
        #[Min(1)] public ?int $asset_id = null,
        #[Regex('/^[a-f0-9]{64}$/D')] public ?string $acknowledged_warnings_hash = null,
    ) {}
}
