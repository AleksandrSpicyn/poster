<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Repositories\ProjectRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_get_unknown_outcomes')]
#[Description('Число операций с неизвестным исходом в разрешённом проекте. Loopling входит в генерации. Только чтение, без повтора или опроса провайдера.')]
#[IsReadOnly]
final class GetUnknownOutcomes extends ScopedProjectTool
{
    public function __construct(private readonly ProjectRepository $projects) {}

    protected function forProject(Request $request, int $project): Response|ResponseFactory
    {
        $counts = $this->projects->unknownOutcomes($project);

        if ($counts === null) {
            return Response::error('project_access_denied');
        }

        return Response::structured(['observed_at' => now()->toISOString(), ...$counts]);
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'observed_at' => $schema->string()->required(),
            'publications' => $schema->integer()->required(),
            'generations' => $schema->integer()->required(),
            'loopling_replay_pending' => $schema->integer()->required(),
            'upscales' => $schema->integer()->required(),
            'scripts' => $schema->integer()->required(),
        ];
    }
}
