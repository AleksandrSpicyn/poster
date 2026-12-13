<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Classes\Story\Snapshot;
use App\Data\Shots\PreparationCostReportData;
use App\Models\EpisodeRevision;
use App\Repositories\EpisodeRevisionRepository;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use JsonException;

final class ReconcilePreparationCosts extends Command
{
    protected $signature = 'billing:reconcile-preparation {project} {series} {revision} {--file= : JSON полной сверки расходов вне видеоквитанций} {--previous= : Хеш заменяемой сверки}';

    protected $description = 'Показать состав редакции или записать проверенные затраты на подготовку и ремонт';

    public function handle(EpisodeRevisionRepository $revisions): int
    {
        $ids = array_map(fn(string $key): mixed => filter_var($this->argument($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), ['project', 'series', 'revision']);
        [$project, $series, $id] = $ids;

        if (! is_int($project) || ! is_int($series) || ! is_int($id)) {
            $this->error('Укажите положительные целые идентификаторы проекта, сериала и редакции.');

            return self::INVALID;
        }
        $revision = $revisions->qualityCohort($id, $series, $project);

        if (! $revision instanceof EpisodeRevision) {
            $this->error('Редакция не найдена в этом проекте и сериале.');

            return self::FAILURE;
        }

        $path = $this->option('file');

        if ($path === null) {
            $this->line('cohort_hash=' . PreparationCostReportData::cohortHash($revision));

            if ($revision->preparation_cost_report !== null) {
                $this->line('report_hash=' . Snapshot::hash($revision->preparation_cost_report));
            }

            return self::SUCCESS;
        }

        $path = $path === '' || str_contains($path, "\0") ? false : realpath($path);

        if ($path === false || ! is_file($path) || ! is_readable($path)) {
            $this->error('Укажите доступный локальный файл сверки.');

            return self::INVALID;
        }
        $json = file_get_contents($path, length: 1_048_577);

        if ($json === false || strlen($json) > 1_048_576) {
            $this->error('Файл должен помещаться в 1 МиБ.');

            return self::INVALID;
        }

        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);

            if (! is_array($data) || array_is_list($data)) {
                $this->error('Ожидается объект JSON.');

                return self::INVALID;
            }
            $report = PreparationCostReportData::validateAndCreate($data);
            $previous = $this->option('previous');
            $revisions->reconcilePreparationCosts($id, $series, $project, $report, is_string($previous) ? $previous : null);
            $this->line('report_hash=' . Snapshot::hash($report->snapshot()));
        } catch (JsonException|ModelNotFoundException|ValidationException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
