<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Episodes\ImportEpisodeAssemblyAction;
use Illuminate\Console\Command;

final class ImportEpisodeAssembly extends Command
{
    protected $signature = 'episodes:import-assembly {project} {series} {episode} {version : Approved screenplay number} {file} {sha256}';

    protected $description = 'Stage a finished MP4 for review without accepting or publishing it';

    public function handle(ImportEpisodeAssemblyAction $action): int
    {
        $assembly = $action->run(
            (int) $this->argument('project'),
            (int) $this->argument('series'),
            (int) $this->argument('episode'),
            (int) $this->argument('version'),
            (string) $this->argument('file'),
            (string) $this->argument('sha256'),
        );
        $this->info("Assembly {$assembly->id}: {$assembly->status->value}, {$assembly->duration_ms} ms.");

        return self::SUCCESS;
    }
}
