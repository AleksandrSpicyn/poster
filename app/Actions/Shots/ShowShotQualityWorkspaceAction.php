<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Models\EpisodeRevision;
use App\Models\Prompt;
use App\Models\Series;
use App\Models\Shot;
use App\Repositories\ShotRepository;
use App\Tasks\Shots\AssertShotGenerationContext;
use App\Tasks\Shots\CompareReviewedTakes;
use App\Tasks\Shots\CompileShotPreview;
use App\Tasks\Shots\ResolvePlannedShotState;
use Illuminate\Validation\ValidationException;

final readonly class ShowShotQualityWorkspaceAction
{
    public function __construct(private ShotRepository $shots, private AssertShotGenerationContext $context, private PrepareShotGenerationInputSubAction $prepare, private CompileShotPreview $compiler, private CompareReviewedTakes $lab, private ResolvePlannedShotState $continuity) {}

    /** @return array<string, mixed> */
    public function run(Shot $shot, EpisodeRevision $revision, Series $series): array
    {
        $versions = $this->shots->qualityHistory($revision, $series->project_id, $series->id, $shot);
        $shot = $this->shots->withLatestReviews($versions->findOrFail($shot->id));
        $history = $shot->prompts->mapWithKeys(static fn(Prompt $take): array => [$take->id => [
            'version' => $take->latestReview->version ?? 0, 'human_version' => $take->humanReview?->version,
            'decision' => $take->humanReview?->decision->value, 'observations' => $take->humanReview?->observations,
        ]]);
        $data = ['lab' => $this->lab->run($shot, $versions)['variants'], 'reviews' => (object) $history->all(),
            'state' => ['before' => $shot->direction()->state_before ?? [], 'after' => $shot->direction()->state_after ?? []]];

        try {
            $current = $this->context->run($shot, allowDraftPreview: true);
            $snapshot = $this->prepare->run($current, null, null);

            return [...$data, 'state' => $snapshot['planned_state'] ?? $data['state'], 'payload' => $this->compiler->run($snapshot),
                'estimate' => $snapshot['loopling_quote'] ?? null, 'reference_ids' => $snapshot['reference_media_ids'],
                'unverified_rights_ids' => array_keys(array_filter((array) ($snapshot['asset_rights'] ?? []), static fn($right): bool => $right === 'unknown')),
                'source_location_warning' => $snapshot['source_location_warning'] ?? null,
                'missing_dialogue_delivery_lines' => $snapshot['missing_dialogue_delivery_lines'] ?? [], 'errors' => []];
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (! isset($errors['continuity'])) {
                try {
                    $data['state'] = $this->continuity->run($this->shots->withSceneShots($shot))->toArray();
                } catch (ValidationException $continuityError) {
                    $errors += $continuityError->errors();
                }
            }

            return [...$data, 'payload' => null, 'estimate' => null, 'reference_ids' => [], 'unverified_rights_ids' => [], 'errors' => $errors];
        }
    }
}
