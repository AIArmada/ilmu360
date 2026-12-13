<?php

namespace App\Features\Contributions\Actions;

use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Contributions\Support\ContributionEntityMetadata;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

class SubmitContributionCreateRequestAction
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $proposedData
     * @return ContributionRequest
     */
    public function handle(
        ContributionSubjectType $subjectType,
        Model $proposer,
        array $proposedData,
        ?string $proposerNote = null,
        ?Model $entity = null,
    ): Model {
        if (! in_array($subjectType, [
            ContributionSubjectType::Institution,
            ContributionSubjectType::Person,
            ContributionSubjectType::Reference,
        ], true)) {
            throw new RuntimeException('Only institution, person, and reference creation requests are currently supported.');
        }

        $entityMetadata = $entity instanceof Model
            ? ContributionEntityMetadata::for($entity)
            : null;

        $request = ContributionRequest::query()->create([
            'type' => ContributionRequestType::Create,
            'subject_type' => $entityMetadata['subject_type'] ?? $subjectType,
            'entity_type' => $entityMetadata['entity_type'] ?? null,
            'entity_id' => $entityMetadata['entity_id'] ?? null,
            'proposer_id' => $proposer->getKey(),
            'status' => ContributionRequestStatus::Pending,
            'proposed_data' => $proposedData,
            'proposer_note' => $proposerNote,
        ]);

        if (! $request->exists) {
            throw new RuntimeException('Contribution request was not saved.');
        }

        return $request;
    }
}
