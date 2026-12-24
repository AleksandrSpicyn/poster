<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Shots\InspectArchiveVideoAction;
use App\Classes\Story\ArchivePerformance;
use App\Data\Shots\TakeTranscriptData;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;
use SplFileObject;
use Symfony\Component\Console\Output\OutputInterface;

final class InspectArchive extends Command
{
    protected $signature = 'quality:archive {videos* : Локальные MP4}
        {--inspection=* : Сохранённый JSON инспектора с SHA-256 видео}
        {--plan= : JSON с dialogue для одного видео}
        {--transcript= : JSON с transcript для указанного плана}
        {--performance= : Локальные замеры внешности и интонации в JSONL}
        {--reference= : CSV замеров готовых серий для сравнения монтажа}';

    protected $description = 'Проверить архивные видео без обращения к провайдерам, по одной строке JSON на файл';

    public function handle(InspectArchiveVideoAction $action): int
    {
        try {
            $reports = [];

            foreach ($this->option('inspection') as $file) {
                $payload = json_decode((string) file_get_contents($this->local($file ?? '')), true, flags: JSON_THROW_ON_ERROR);
                $report = is_array($payload) ? ($payload['result'] ?? $payload) : null;

                if (! is_array($report) || ! is_string($hash = $report['media_sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $hash)
                    || isset($reports[$hash]) || ! is_array($report['findings'] ?? null) || ! array_is_list($report['findings'])) {
                    throw new RuntimeException('Нужен один отчёт инспектора на каждую контрольную сумму.');
                }
                $reports[$hash] = $report;
            }

            $files = [];

            foreach ($this->argument('videos') as $file) {
                $path = $this->local($file);
                $files[$path] = hash_file('sha256', $path) ?: throw new RuntimeException('Не удалось прочитать файл.');
            }

            if (array_diff(array_keys($reports), $files) !== []) {
                throw new RuntimeException('Контрольная сумма отчёта не соответствует видео.');
            }

            $plan = [];
            $transcript = null;
            $script = $this->option('plan');
            $words = $this->option('transcript');

            if (is_string($script) || is_string($words)) {
                if (count($files) !== 1 || ! is_string($script)) {
                    throw new RuntimeException('Для проверки реплик укажите один файл и его план.');
                }

                $plan = data_get(json_decode((string) file_get_contents($this->local($script)), true, flags: JSON_THROW_ON_ERROR), 'dialogue');

                if (! is_array($plan) || ! array_is_list($plan) || $plan === []) {
                    throw new RuntimeException('В плане нет реплик.');
                }

                foreach ($plan as $line) {
                    if (! is_array($line) || ! is_string($line['text'] ?? null) || trim($line['text']) === '' || ! is_int($line['start_ms'] ?? null)
                        || ! is_int($line['end_ms'] ?? null) || $line['start_ms'] < 0 || $line['end_ms'] <= $line['start_ms']) {
                        throw new RuntimeException('Для каждой реплики нужны текст и временной интервал.');
                    }
                }

                if (is_string($words)) {
                    $input = data_get(json_decode((string) file_get_contents($this->local($words)), true, flags: JSON_THROW_ON_ERROR), 'transcript');

                    if (! is_array($input) || ($input['media_sha256'] ?? null) !== reset($files)) {
                        throw new RuntimeException('Расшифровка относится к другому файлу.');
                    }
                    $transcript = TakeTranscriptData::validateAndCreate($input);
                }
            }

            $measurements = $this->option('performance');
            $performance = is_string($measurements) ? ArchivePerformance::read($this->local($measurements), $files) : [];
            $reference = $this->option('reference');
            $ranges = is_string($reference) ? $this->ranges($this->local($reference)) : [];
        } catch (RuntimeException|JsonException|ValidationException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $failed = false;

        foreach ($files as $path => $hash) {
            try {
                $result = $action->run($path, $hash, $reports[$hash] ?? [], $ranges, $plan, $transcript);

                if (isset($performance[$hash])) {
                    $result = ArchivePerformance::attach($result, $performance[$hash]);
                }
            } catch (RuntimeException|ValidationException $error) {
                $failed = true;
                $result = ['error' => $error->getMessage()];
            }

            $this->output->writeln(json_encode(['file' => $path, 'media_sha256' => $hash, ...$result], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function local(string $file): string
    {
        $path = realpath($file);

        if ($file === '' || $path === false || ! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Нужен доступный локальный файл.');
        }

        return $path;
    }

    /** @return array<string,list<float>> */
    private function ranges(string $path): array
    {
        $csv = new SplFileObject($path);
        $csv->setCsvControl(';', '"', '');
        $header = $csv->fgetcsv();
        $ranges = [];
        $columns = [];

        foreach (['candidates_per_min', 'median_gap_s', 'first_s', 'integrated_lufs', 'lra_lu'] as $key) {
            $column = ! is_array($header) ? false : array_search($key, $header, true);

            if (! is_int($column)) {
                throw new RuntimeException('Отсутствует колонка замеров ' . $key);
            }
            $columns[$key] = $column;
        }

        while (is_array($row = $csv->fgetcsv())) {
            if ($row === [null]) {
                continue;
            }

            foreach ($columns as $key => $column) {
                $value = $row[$column] ?? null;

                if ($value === '' && $key === 'first_s') {
                    continue;
                }

                if (! is_numeric($value) || ! is_finite((float) $value)) {
                    throw new RuntimeException('Некорректный замер ' . $key);
                }
                $ranges[$key][] = (float) $value;
            }
        }

        return $ranges ?: throw new RuntimeException('Нет данных для сравнения.');
    }
}
