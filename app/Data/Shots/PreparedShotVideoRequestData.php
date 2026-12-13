<?php

declare(strict_types=1);

namespace App\Data\Shots;

use App\Data\VideoGenerationRequestData;

final readonly class PreparedShotVideoRequestData
{
    /** @param list<array{media_id:int,sha256:string,duration_ms:int}> $audioInputs */
    public function __construct(public VideoGenerationRequestData $request, public string $openingSha256, public array $audioInputs) {}
}
