<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Episodes\ImportEpisodeReleaseAction;
use App\Data\Episodes\ImportedEpisodeData;
use App\Enums\ChannelType;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use RuntimeException;

final class ImportEpisodeRelease extends Command
{
    protected $signature = 'episodes:import-release {project} {series} {channel} {platform} {manifest} {slot : ISO 8601 with timezone}';

    protected $description = 'Import one finished episode and schedule its ordered parts on one connected channel';

    public function handle(ImportEpisodeReleaseAction $action): int
    {
        $path = realpath((string) $this->argument('manifest'));

        if ($path === false || ! is_file($path)) {
            throw new RuntimeException('Import manifest not found.');
        }

        $input = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($input)) {
            throw new RuntimeException('Expected an episode manifest.');
        }

        $action->run(
            (int) $this->argument('project'),
            (int) $this->argument('series'),
            (int) $this->argument('channel'),
            ChannelType::from((string) $this->argument('platform')),
            ImportedEpisodeData::validateAndCreate($input),
            dirname($path),
            Carbon::parse((string) $this->argument('slot'))->setTimezone(config()->string('app.timezone')),
        );
        $this->info('Episode release scheduled.');

        return self::SUCCESS;
    }
}
