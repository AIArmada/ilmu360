<?php

namespace App\Features\Contributions\Actions;

use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressAssignments;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\References\Enums\ReferenceStatus;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\Contracts\InstitutionClaimGuard;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Exceptions\ContributionRequestAlreadyReviewedException;
use App\Features\Contributions\Exceptions\ContributionRequestNotPendingException;
use App\Features\Contributions\Support\ContributionModel;
use App\Features\Contributions\Support\ContributionRequestNotifier;
use App\Features\DonationChannels\Api\DonationQrWorkflow;
use App\Features\Events\Api\EventAuthoring;
use App\Features\Events\Api\EventMedia;
use App\Features\Events\Api\EventModeration;
use App\Features\Institutions\Api\InstitutionWorkflow;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Api\PersonWorkflow;
use App\Features\References\Api\ReferenceWorkflow;
use App\Platform\Concurrency\MapsIdentityLock;
use App\Platform\Media\MediaCollectionSync;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

class ApproveContributionRequestAction
{
    use AsAction;

    public function __construct(
        private readonly EventModeration $eventModeration,
        private readonly DonationQrWorkflow $donationQrMedia,
        private readonly MediaCollectionSync $mediaCollectionSync,
        private readonly EventAuthoring $eventAuthoring,
        private readonly EventMedia $eventMedia,
        private readonly ContributionRequestNotifier $contributionRequestNotifications,
        private readonly MembershipCommands $membershipCommands,
        private readonly InstitutionWorkflow $institutionWorkflow,
        private readonly PersonWorkflow $personWorkflow,
        private readonly ReferenceWorkflow $referenceWorkflow,
        private readonly InstitutionClaimGuard $institutionClaims,
        private readonly MapsIdentityLock $mapsIdentityLock,
    ) {}

    /**
     * @param  \App\Features\Contributions\Models\ContributionRequest  $request
     * @return \App\Features\Contributions\Models\ContributionRequest
     */
    public function handle(Model $request, Model $reviewer, ?string $reviewerNote = null): Model
    {
        if (! $request->isPending()) {
            throw new ContributionRequestNotPendingException('Only pending contribution requests can be approved.');
        }

        $approve = function () use ($request, $reviewer, $reviewerNote): void {
            DB::transaction(function () use ($request, $reviewer, $reviewerNote): void {
                ContributionModel::query('contribution_request')->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
                $request->refresh();

                if (! $request->isPending()) {
                    throw new ContributionRequestNotPendingException('Only pending contribution requests can be approved.');
                }

                if (! $reviewer instanceof Authenticatable) {
                    throw new AuthorizationException;
                }

                if ($request->type === ContributionRequestType::Update
                    && (string) $request->proposer_id === (string) $reviewer->getKey()) {
                    throw new AuthorizationException(__('A different reviewer must approve this update.'));
                }

                Gate::forUser($reviewer)->authorize('review', $request);

                if ($request->type === ContributionRequestType::Create) {
                    $entity = $this->approveCreateRequest($request, (string) $reviewer->getKey());

                    $request->forceFill([
                        'entity_type' => $entity->getMorphClass(),
                        'entity_id' => (string) $entity->getKey(),
                    ]);
                    $this->recordApproval($request, $reviewer, $reviewerNote);

                    return;
                }

                $entity = $request->entity;

                if (! $entity instanceof Model) {
                    throw ValidationException::withMessages([
                        'reviewer_note' => __('The target record for this update request no longer exists.'),
                    ]);
                }

                $lockedEntity = $entity->newQuery()->whereKey($entity->getKey())->lockForUpdate()->first();

                if (! $lockedEntity instanceof Model) {
                    throw ValidationException::withMessages([
                        'reviewer_note' => __('The target record for this update request no longer exists.'),
                    ]);
                }

                $entity = $lockedEntity;

                $write = function () use ($request, $entity, $reviewer, $reviewerNote): void {
                    $this->applyApprovedUpdate($request, $entity);
                    $this->recordApproval($request, $reviewer, $reviewerNote);
                };

                if ($entity instanceof HasMedia) {
                    $this->mediaCollectionSync->cleanUpFailedWrites($entity, $write);
                } else {
                    $write();
                }
            });
        };

        $runApproval = function () use ($request, $reviewer, $approve): void {
            if (! $reviewer instanceof Authenticatable) {
                throw new AuthorizationException;
            }

            if ($request->type === ContributionRequestType::Update
                && (string) $request->proposer_id === (string) $reviewer->getKey()) {
                throw new AuthorizationException(__('A different reviewer must approve this update.'));
            }

            Gate::forUser($reviewer)->authorize('review', $request);

            if ($request->subject_type !== ContributionSubjectType::Institution) {
                $approve();

                return;
            }

            /** @var array<string, mixed> $proposed */
            $proposed = $request->proposed_data ?? [];

            // Serialize same-identity submits and approvals with the submit
            // path's Maps identity lock (derived from the raw proposed
            // address on purpose, for parity). Cross-identity races are
            // backstopped by the request row lock below plus the pending-claim
            // check, since the lock key cannot cover identities the proposal
            // does not carry.
            $this->mapsIdentityLock->handle(
                ['address' => $this->addressPayload($proposed)],
                function () use ($approve, $request, $proposed): void {
                    $request->refresh();

                    if ($request->status === ContributionRequestStatus::Approved) {
                        // A second approver got here on a stale Pending snapshot
                        // after the first approval committed. Name the outcome
                        // precisely; the API resolves a fresh model so it
                        // practically never reaches this branch (direct callers
                        // with stale snapshots do).
                        throw new ContributionRequestAlreadyReviewedException(__('This request has already been reviewed. Please refresh to see its current status.'));
                    }

                    if (! $request->isPending()) {
                        throw new ContributionRequestNotPendingException('Only pending contribution requests can be approved.');
                    }

                    foreach ($this->conflictingClaimProbes($request, $proposed) as $probe) {
                        $this->assertNoConflictingInstitutionClaim($request, $probe);
                    }

                    $approve();
                }
            );
        };

        // Owner-scoped models (for example Reference) must always resolve,
        // even when an admin session has a different owner context set.
        OwnerContext::withOwner(null, $runApproval);

        $freshRequest = $request->fresh(['entity', 'proposer', 'reviewer']) ?? $request;

        DB::afterCommit(function () use ($freshRequest): void {
            try {
                $this->contributionRequestNotifications->notifyRequestApproved($freshRequest);
            } catch (Throwable $exception) {
                Log::warning('Contribution approval notification failed after commit.', [
                    'contribution_request_id' => (string) $freshRequest->getKey(),
                    'exception' => $exception,
                ]);
            }
        });

        return $freshRequest;
    }

    /**
     * Probe states the approval re-check evaluates: the submitted identity,
     * except that creates audit the staged entity's current name and
     * addresses (an admin may have corrected them after submission), and
     * name-only updates fall back to the target entity's current addresses
     * for locality since the proposal carries none.
     *
     * Every probe address is pre-normalized with pure array reads: the guard
     * must not re-run persistence normalization on them, which would throw on
     * stale geography and could trigger remote Maps lookups per check.
     *
     * @param  \App\Features\Contributions\Models\ContributionRequest  $request
     * @param  array<string, mixed>  $proposed
     * @return list<array{name: mixed, address: array<string, mixed>}>
     */
    private function conflictingClaimProbes(Model $request, array $proposed): array
    {
        $entity = $request->entity;

        if ($request->type === ContributionRequestType::Create
            && $entity instanceof Model
            && ContributionModel::isInstitution($entity)
        ) {
            $institution = ContributionModel::assert($entity, 'institution');
            $addresses = $this->entityProbeAddresses($institution);

            if ($addresses === []) {
                $addresses = [$this->addressPayload($proposed)];
            }

            return array_map(
                fn (array $address): array => ['name' => $institution->getAttribute('name'), 'address' => $this->institutionClaims->normalizeAddress($address)],
                $addresses,
            );
        }

        $proposedAddress = $this->institutionClaims->normalizeAddress($this->addressPayload($proposed));
        $hasProposedAddress = array_any($proposedAddress, fn ($value) => ! in_array($value, [null, [], ''], true));

        $name = $proposed['name'] ?? null;

        if ((! is_string($name) || trim($name) === '') && $hasProposedAddress && $entity instanceof Model && ContributionModel::isInstitution($entity)) {
            // The update moves the institution without renaming it: check the
            // current name against the new locality.
            $name = $entity->getAttribute('name');
        }

        if ($request->type === ContributionRequestType::Update
            && ! $hasProposedAddress
            && $entity instanceof Model
            && ContributionModel::isInstitution($entity)
            && ($addresses = $this->entityProbeAddresses(ContributionModel::assert($entity, 'institution'))) !== []
        ) {
            return array_map(
                fn (array $address): array => ['name' => $name, 'address' => $this->institutionClaims->normalizeAddress($address)],
                $addresses,
            );
        }

        return [['name' => $name, 'address' => $proposedAddress]];
    }

    /**
     * Raw stored-row address shapes; normalized by the caller with
     * {@see InstitutionClaimGuard::normalizeAddress()}.
     *
     * @param  \App\Features\Institutions\Models\Institution  $entity
     * @return list<array<string, mixed>>
     */
    private function entityProbeAddresses(Model $entity): array
    {
        $addresses = [];

        foreach ($entity->addresses()->with('areaAssignments')->get() as $address) {
            $assignments = AddressAssignments::forAddress($address);

            $addresses[] = [
                'country_id' => $address->getAttribute('country_id'),
                'state_id' => $address->getAttribute('state_id'),
                'city_id' => $address->getAttribute('city_id'),
                'area_assignments' => $assignments,
                'google_maps_url' => $address->getAttribute('google_maps_url'),
                'google_place_id' => $address->getAttribute('google_place_id'),
                'google_feature_id' => $address->getAttribute('google_feature_id'),
                'google_cid' => $address->getAttribute('google_cid'),
                'google_entity_id' => $address->getAttribute('google_entity_id'),
            ];
        }

        return $addresses;
    }

    /**
     * Re-run the duplicate guard at approval time: the submit-time check may
     * predate a conflicting submission, and two reviewers may approve
     * conflicting requests concurrently. The request excludes its own staged
     * or target entity and its own pending claim so clean approvals pass.
     *
     * @param  \App\Features\Contributions\Models\ContributionRequest  $request
     * @param  array<string, mixed>  $state
     */
    private function assertNoConflictingInstitutionClaim(Model $request, array $state): void
    {
        $excludeInstitutionId = null;

        if ($request->type === ContributionRequestType::Update
            && is_string($request->entity_id)
            && $request->entity_id !== ''
        ) {
            $excludeInstitutionId = $request->entity_id;
        } elseif ($request->entity instanceof Model && ContributionModel::isInstitution($request->entity)) {
            $excludeInstitutionId = (string) $request->entity->getKey();
        }

        $conflict = $this->institutionClaims->institutionDuplicateExists($state, $excludeInstitutionId, true)
            || $this->institutionClaims->pendingInstitutionClaimExists($state, (string) $request->getKey(), true);

        if ($conflict) {
            throw ValidationException::withMessages([
                'reviewer_note' => __('Cannot approve this request because another institution or pending submission already claims the same Google Maps place or name and locality. Reject the conflicting submission first.'),
            ]);
        }
    }

    /**
     * @param  \App\Features\Contributions\Models\ContributionRequest  $request
     */
    private function approveCreateRequest(Model $request, string $reviewerId): Model
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->proposed_data ?? [];

        $entity = $request->entity;

        if ($entity instanceof Model && ContributionModel::isInstitution($entity)) {
            $entity = ContributionModel::assert($entity, 'institution');
            $this->institutionWorkflow->changeStatus((string) $entity->getKey(), 'verified');
            $this->attachAsOwnerIfSupported($request->proposer, $entity);

            return $entity;
        }

        if ($entity instanceof Model && ContributionModel::isPerson($entity)) {
            $entity = ContributionModel::assert($entity, 'person');
            $this->personWorkflow->changeStatus((string) $entity->getKey(), 'verified');
            $this->attachAsOwnerIfSupported($request->proposer, $entity);

            return $entity;
        }

        if ($entity instanceof Model && ContributionModel::isReference($entity)) {
            $entity = ContributionModel::assert($entity, 'reference');
            $this->referenceWorkflow->changeStatus((string) $entity->getKey(), ReferenceStatus::Verified, $reviewerId);

            return $entity;
        }

        return match ($request->subject_type) {
            ContributionSubjectType::Institution => $this->createInstitutionFromRequest($payload),
            ContributionSubjectType::Person => $this->createPersonFromRequest($request, $payload),
            ContributionSubjectType::Reference => $this->createReferenceFromRequest($payload, $reviewerId),
            default => throw new RuntimeException('Unsupported create request subject.'),
        };
    }

    /**
     * @param  \App\Features\Contributions\Models\ContributionRequest  $request
     */
    private function applyApprovedUpdate(Model $request, Model $entity): void
    {
        $this->validateGalleryCapacity($request, $entity);

        /** @var array<string, mixed> $payload */
        $payload = $request->proposed_data ?? [];
        $dirtyBeforeSave = ContributionModel::isEvent($entity)
            ? $this->eventAuthoring->applyContributionUpdate((string) $entity->getKey(), $payload)
            : $this->applyDirectoryUpdate($entity, $payload);

        if (ContributionModel::isEvent($entity) && $dirtyBeforeSave !== []) {
            $this->eventModeration->handleSensitiveChange((string) $entity->getKey(), $dirtyBeforeSave);
        }

        if (ContributionModel::isEvent($entity)
            || ContributionModel::isInstitution($entity)
            || ContributionModel::isPerson($entity)
            || ContributionModel::isReference($entity)
        ) {
            $this->applyStagedMedia($request, $entity);
        }
    }

    /** @param \App\Features\Contributions\Models\ContributionRequest $request */
    private function recordApproval(Model $request, Model $reviewer, ?string $reviewerNote): void
    {
        $now = now();

        if (! $request->forceFill([
            'reviewer_id' => $reviewer->getKey(),
            'reviewer_note' => $reviewerNote,
            'status' => ContributionRequestStatus::Approved,
            'reviewed_at' => $now,
            'approved_at' => $now,
            'last_state_change_at' => $now,
        ])->save()) {
            throw new RuntimeException('Contribution request state could not be saved.');
        }
    }

    /** @param \App\Features\Contributions\Models\ContributionRequest $request */
    private function validateGalleryCapacity(Model $request, Model $entity): void
    {
        if ((! ContributionModel::isEvent($entity) && ! ContributionModel::isInstitution($entity))
            || ! $entity instanceof HasMedia) {
            return;
        }

        $incoming = $request->getMedia('pending_media')
            ->filter(fn (Media $media): bool => $media->getCustomProperty('contribution_field') === 'gallery')
            ->count();

        if ($incoming > 0 && $entity->getMedia('gallery')->count() + $incoming > 10) {
            throw ValidationException::withMessages([
                'gallery' => __('Approving this update would exceed the ten-image gallery limit.'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function applyDirectoryUpdate(Model $entity, array $payload): array
    {
        if (ContributionModel::isInstitution($entity)) {
            return $this->institutionWorkflow->applyContribution((string) $entity->getKey(), $payload);
        }

        if (ContributionModel::isPerson($entity)) {
            return $this->personWorkflow->applyContribution((string) $entity->getKey(), $payload);
        }

        if (ContributionModel::isReference($entity)) {
            return $this->referenceWorkflow->applyContribution((string) $entity->getKey(), $payload);
        }

        throw new RuntimeException('Unsupported contribution entity type.');
    }

    /**
     * Apply media that a non-privileged contributor staged on the pending request.
     *
     * @param  \App\Features\Contributions\Models\ContributionRequest  $request
     */
    private function applyStagedMedia(Model $request, Model $entity): void
    {
        $staged = $request->getMedia('pending_media');

        if ($staged->isEmpty()) {
            return;
        }

        if (ContributionModel::isEvent($entity)) {
            $this->eventMedia->applyStagedMedia(
                (string) $entity->getKey(),
                $request->getMorphClass(),
                (string) $request->getKey(),
                array_values($staged->map(fn (Media $media): string => (string) $media->getKey())->all()),
            );

            return;
        }

        $directoryEntity = match (true) {
            ContributionModel::isInstitution($entity) => ContributionModel::assert($entity, 'institution'),
            ContributionModel::isPerson($entity) => ContributionModel::assert($entity, 'person'),
            default => ContributionModel::assert($entity, 'reference'),
        };

        $this->mediaCollectionSync->applyStagedMedia(
            $directoryEntity,
            $staged,
            fn (Media $media): bool => $this->applySpecialStagedMedia($directoryEntity, $media),
        );
    }

    private function applySpecialStagedMedia(HasMedia $entity, Media $media): bool
    {
        if ((string) $media->getCustomProperty('contribution_field', 'cover') !== 'donation_qr') {
            return false;
        }

        $this->donationQrMedia->attachStagedDonationQr($entity->getMorphClass(), (string) $entity->getKey(), (string) $media->getKey());

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return \App\Features\Institutions\Models\Institution
     */
    private function createInstitutionFromRequest(array $payload): Model
    {
        $institutionId = $this->institutionWorkflow->createVerifiedFromContribution($payload);

        return ContributionModel::query('institution')->findOrFail($institutionId);
    }

    /**
     * @param  \App\Features\Contributions\Models\ContributionRequest  $request
     * @param  array<string, mixed>  $payload
     * @return \App\Features\Persons\Models\Person
     */
    private function createPersonFromRequest(Model $request, array $payload): Model
    {
        $address = $this->addressPayload($payload);
        $personId = $this->personWorkflow->createVerifiedFromContribution([
            ...$payload,
            'address' => $address,
        ]);
        $person = ContributionModel::query('person')->findOrFail($personId);
        $this->attachAsOwnerIfSupported($request->proposer, $person);

        return $person;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return \App\Features\References\Models\Reference
     */
    private function createReferenceFromRequest(array $payload, string $reviewerId): Model
    {
        $referenceId = $this->referenceWorkflow->createVerifiedFromContribution($payload, $reviewerId);

        return ContributionModel::query('reference')->withoutOwnerScope()->findOrFail($referenceId);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function addressPayload(array $payload): array
    {
        return is_array($payload['address'] ?? null) ? $payload['address'] : [];
    }

    private function attachAsOwnerIfSupported(?Model $user, Model $entity): void
    {
        if (! $user instanceof Model || ContributionModel::isInstitution($entity)) {
            return;
        }

        $this->membershipCommands->assignOwner(
            MemberSubjectType::Person,
            (string) $entity->getKey(),
            (string) $user->getKey(),
        );
    }
}
