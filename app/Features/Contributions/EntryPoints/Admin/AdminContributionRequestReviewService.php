<?php

declare(strict_types=1);

namespace App\Features\Contributions\EntryPoints\Admin;

use App\Features\Contributions\Api\ContributionRequestLifecycle;
use App\Features\Contributions\Api\ContributionReviewAccess;
use App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\ContributionRequestResource;
use App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\Support\ContributionRequestPresenter;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Api\Data\EventChangeConfirmation;
use App\Models\User;
use App\Platform\Api\Admin\AdminResourceRegistry;
use App\Platform\Api\Admin\Concerns\ProvidesWorkflowResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final readonly class AdminContributionRequestReviewService
{
    use ProvidesWorkflowResponse;

    public function __construct(
        private AdminResourceRegistry $registry,
        private ContributionReviewAccess $contributionReviewAccess,
        private ContributionRequestLifecycle $contributionRequestLifecycle,
    ) {}

    public function canReview(?User $actor = null): bool
    {
        return $actor instanceof User && $actor->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    /**
     * @return array{data: array{resource: array<string, mixed>, record: array<string, mixed>, schema: array<string, mixed>}}
     */
    public function schema(string $recordKey, ?User $actor = null): array
    {
        abort_unless($this->canReview($actor), 403);
        abort_unless($actor instanceof User, 403);

        $request = $this->resolveContributionRequest($recordKey, $actor);

        return [
            'data' => [
                'resource' => $this->registry->metadata(ContributionRequestResource::class),
                'record' => $this->registry->serializeRecordDetail(ContributionRequestResource::class, $request),
                'schema' => [
                    'action' => 'review_contribution_request',
                    'method' => 'POST',
                    'endpoint' => route('api.admin.contribution-requests.review', ['recordKey' => $request->getRouteKey()], false),
                    'defaults' => [
                        'action' => 'approve',
                        'reason_code' => null,
                        'reviewer_note' => null,
                    ],
                    'fields' => [
                        [
                            'name' => 'action',
                            'type' => 'string',
                            'required' => true,
                            'default' => 'approve',
                            'allowed_values' => ['approve', 'reject'],
                        ],
                        [
                            'name' => 'reason_code',
                            'type' => 'string',
                            'required' => false,
                            'allowed_values' => array_keys(ContributionRequestPresenter::rejectionReasonOptions()),
                        ],
                        [
                            'name' => 'reviewer_note',
                            'type' => 'string',
                            'required' => false,
                            'max_length' => 2000,
                        ],
                    ],
                    'conditional_rules' => [
                        [
                            'field' => 'reason_code',
                            'required_when' => ['action' => ['reject']],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{data: array{resource: array<string, mixed>, record: array<string, mixed>}}
     */
    public function review(string $recordKey, array $payload, ?User $actor = null): array
    {
        abort_unless($this->canReview($actor), 403);
        abort_unless($actor instanceof User, 403);

        $request = $this->resolveContributionRequest($recordKey, $actor);

        $validated = Validator::make($payload, [
            'action' => ['required', 'string', Rule::in(['approve', 'reject'])],
            'reason_code' => [
                'nullable',
                'string',
                Rule::in(array_keys(ContributionRequestPresenter::rejectionReasonOptions())),
                Rule::requiredIf(static fn (): bool => ($payload['action'] ?? null) === 'reject'),
            ],
            'reviewer_note' => ['nullable', 'string', 'max:2000'],
            'confirm_change' => ['sometimes', 'boolean'],
            'public_message' => ['nullable', 'string', 'max:2000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
            'change_resolution' => ['nullable', 'string', Rule::in(['same_event', 'different_event'])],
            'reviewed_diff' => ['nullable', 'array'],
        ])->validate();

        $action = (string) $validated['action'];
        $reviewerNote = filled($validated['reviewer_note'] ?? null) ? (string) $validated['reviewer_note'] : null;
        $confirmation = self::eventChangeConfirmation($validated);

        match ($action) {
            'approve' => $this->contributionRequestLifecycle->approve((string) $request->getKey(), (string) $actor->getKey(), $reviewerNote, $confirmation),
            'reject' => $this->contributionRequestLifecycle->reject((string) $request->getKey(), (string) $actor->getKey(), (string) $validated['reason_code'], $reviewerNote),
            default => throw new \InvalidArgumentException('Unsupported contribution-request review action.'),
        };

        $request->refresh();

        return $this->workflowResponse(ContributionRequestResource::class, $request);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private static function eventChangeConfirmation(array $validated): ?EventChangeConfirmation
    {
        $confirmationKeys = ['confirm_change', 'public_message', 'internal_note', 'change_resolution', 'reviewed_diff'];

        foreach ($confirmationKeys as $key) {
            if (array_key_exists($key, $validated)) {
                return new EventChangeConfirmation(
                    confirmed: (bool) ($validated['confirm_change'] ?? false),
                    publicMessage: filled($validated['public_message'] ?? null) ? (string) $validated['public_message'] : null,
                    internalNote: filled($validated['internal_note'] ?? null) ? (string) $validated['internal_note'] : null,
                    resolution: filled($validated['change_resolution'] ?? null) ? (string) $validated['change_resolution'] : null,
                    reviewedDiff: is_array($validated['reviewed_diff'] ?? null) ? $validated['reviewed_diff'] : null,
                );
            }
        }

        return null;
    }

    private function resolveContributionRequest(string $recordKey, User $actor): ContributionRequest
    {
        $request = ContributionRequest::query()->with('entity')->findOrFail(
            $this->contributionReviewAccess->reviewableRequestId((string) $actor->getKey(), $recordKey)
        );

        return $request->loadMissing(['entity', 'proposer', 'reviewer']);
    }
}
