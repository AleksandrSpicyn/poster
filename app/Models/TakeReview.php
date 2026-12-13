<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TakeReviewDecision;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $prompt_id
 * @property int|null $user_id
 * @property int $version
 * @property string $request_id
 * @property string $request_hash
 * @property int $media_id
 * @property string $media_sha256
 * @property TakeReviewDecision $decision
 * @property int $duration_ms
 * @property int $usable_ms
 * @property array{defects:list<array{start_ms:int,end_ms:int,kind:string,evidence:string,confidence:float}>,usable_intervals:list<array{start_ms:int,end_ms:int}>,observed_state:list<array<string,mixed>>,review_seconds?:int|null,continuity_differences?:list<array{aspect:string,subject:string,planned:string,observed:string}>} $observations
 */
final class TakeReview extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['decision' => TakeReviewDecision::class, 'observations' => 'array'];
}
