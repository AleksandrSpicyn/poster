<?php

declare(strict_types=1);

namespace App\Data\Shots;

use App\Data\VideoGenerationRequestData;

/** @phpstan-import-type InputPin from \App\Classes\Generators\VideoGenerator\Loopling\LooplingInputLinks */
final readonly class PreparedShotVideoRequestData
{
    /**
     * @param list<array{media_id:int,sha256:string,duration_ms:int}> $audioInputs
     * @param array<string, InputPin> $looplingInputs
     */
    public function __construct(public VideoGenerationRequestData $request, public string $openingSha256, public array $audioInputs, public array $looplingInputs = []) {}
}
