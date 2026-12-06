<?php

declare(strict_types=1);

namespace App\Features\Membership\Services;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\CancelMembershipApplicationAction;
use AIArmada\Membership\Models\MembershipApplication as PackageMembershipApplication;
use App\Features\Identity\Api\AccountAdministration;
use App\Features\Identity\Api\AccountInputLimits;
use App\Features\Membership\Actions\ApproveMembershipApplicationAction;
use App\Features\Membership\Actions\DiscardMembershipApplicationAction;
use App\Features\Membership\Actions\RejectMembershipApplicationAction;
use App\Features\Membership\Actions\SubmitMembershipApplicationAction;
use App\Features\Membership\Api\MembershipApplicationDetail;
use App\Features\Membership\Api\MembershipApplications;
use App\Features\Membership\Api\MembershipSubjectCatalog;
use App\Features\Membership\Api\SubmitMembershipApplicationInput;
use App\Platform\Media\MediaCollectionSync;
use App\Platform\Media\StagedUploadFactory;
use App\Platform\Models\MorphModelResolver;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;

/**
 * Membership application boundary: account-scoped reads plus submit, discard,
 * cancel and reviewer approve/reject orchestration.
 *
 * The package Apply/Cancel/Approve/Reject actions remain the canonical
 * membership_applications lifecycle writers. This service owns only the
 * app-side guards, media cleanup and owner-context handling around them.
 */
final readonly class MembershipApplicationsService implements MembershipApplications
{
    public function __construct(
        private SubmitMembershipApplicationAction $submitApplication,
        private DiscardMembershipApplicationAction $discardApplication,
        private CancelMembershipApplicationAction $cancelApplication,
        private ApproveMembershipApplicationAction $approveApplication,
        private RejectMembershipApplicationAction $rejectApplication,
        private MembershipSubjectCatalog $subjectCatalog,
        private MediaCollectionSync $mediaCollectionSync,
        private StagedUploadFactory $stagedUploads,
        private AccountDirectory $accounts,
        private AccountAdministration $accountAdministration,
    ) {}

    public function countsForApplicant(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return OwnerContext::withOwner(null, fn (): array => $this->query()
            ->where('applicant_id', $accountId)
            ->select('status')
            ->selectRaw('count(*) as aggregate')
            ->groupBy('status')
            ->get()
            ->mapWithKeys(fn (Model $row): array => [MembershipValueMapper::stringValue($row->getAttribute('status')) ?? '' => (int) $row->getAttribute('aggregate')])
            ->all());
    }

    public function forApplicantPage(string $accountId, int $page, int $perPage, ?string $status = null, ?string $search = null): array
    {
        if (! Str::isUuid($accountId)) {
            return ['items' => [], 'has_more' => false];
        }

        $page = max(1, min($page, intdiv(PHP_INT_MAX, 100)));
        $perPage = max(1, min(100, $perPage));

        return OwnerContext::withOwner(null, function () use ($accountId, $page, $perPage, $status, $search): array {
            $applications = $this->query()
                ->where('applicant_id', $accountId)
                ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
                ->when(filled($search), function (Builder $query) use ($search): void {
                    $pattern = '%'.addcslashes(trim((string) $search), '\\%_').'%';
                    $query->where(function (Builder $matches) use ($pattern, $search): void {
                        $matches->whereLike('justification', $pattern)
                            ->orWhereLike('subject_type', $pattern)
                            ->orWhereLike('status', $pattern)
                            ->orWhereHasMorph('subject', ['institution', 'person'], fn (Builder $subject) => $subject->whereLike('name', $pattern));
                        foreach (\App\Features\Membership\Api\MemberSubjectType::cases() as $type) {
                            if (str_contains(mb_strtolower($type->label()), mb_strtolower(trim((string) $search)))) {
                                $matches->orWhere('subject_type', $type->value);
                            }
                        }
                        foreach (\AIArmada\Membership\Enums\ApplicationStatus::cases() as $state) {
                            if (str_contains(mb_strtolower($state->label()), mb_strtolower(trim((string) $search)))) {
                                $matches->orWhere('status', $state->value);
                            }
                        }
                    });
                })
                ->with(['reviewer', 'media'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage + 1)
                ->get();

            return [
                'items' => $applications->take($perPage)
                    ->map(fn (Model $application): MembershipApplicationDetail => MembershipValueMapper::applicationDetail($application, $this->subjectCatalog))
                    ->values()
                    ->all(),
                'has_more' => $applications->count() > $perPage,
            ];
        });
    }

    public function find(string $applicationId): ?MembershipApplicationDetail
    {
        if (! Str::isUuid($applicationId)) {
            return null;
        }

        $application = OwnerContext::withOwner(null, fn (): ?Model => $this->query()
            ->with(['reviewer', 'media'])
            ->find($applicationId));

        return $application instanceof Model
            ? MembershipValueMapper::applicationDetail($application, $this->subjectCatalog)
            : null;
    }

    public function submit(SubmitMembershipApplicationInput $input): MembershipApplicationDetail
    {
        return OwnerContext::withOwner(null, fn (): MembershipApplicationDetail => DB::transaction(function () use ($input): MembershipApplicationDetail {
            $application = $this->submitApplication->handle(
                $input->subjectType,
                $input->subjectId,
                $input->accountId,
                $input->justification,
                $input->meta,
            );

            $this->captureProfilePhone($input);

            if ($input->evidenceFiles !== []) {
                if (! $application instanceof HasMedia) {
                    throw new RuntimeException('Membership applications must support evidence media.');
                }

                $files = array_map(
                    $this->stagedUploads->toUploadedFile(...),
                    $input->evidenceFiles,
                );

                $this->mediaCollectionSync->syncMultiple($application, $files, 'evidence');
            }

            return $this->find((string) $application->getKey())
                ?? throw new RuntimeException('Submitted membership application could not be reloaded.');
        }));
    }

    private function captureProfilePhone(SubmitMembershipApplicationInput $input): void
    {
        $phone = trim($input->profilePhone ?? '');

        if ($phone === '') {
            return;
        }

        if (mb_strlen($phone) > AccountInputLimits::PHONE_LENGTH) {
            throw ValidationException::withMessages(['phone' => __('The phone number is too long.')]);
        }

        $this->accounts->lockForUpdate($input->accountId);

        if (filled($this->accounts->profile($input->accountId)?->phone)) {
            return;
        }

        try {
            $this->accountAdministration->update($input->accountId, ['phone' => $phone]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['phone' => __('The phone number has already been taken.')]);
        }
    }

    public function discard(string $applicationId): void
    {
        $this->discardApplication->handle($applicationId);
    }

    public function cancelForApplicant(string $accountId, string $applicationId): ?MembershipApplicationDetail
    {
        if (! Str::isUuid($accountId) || ! Str::isUuid($applicationId)) {
            return null;
        }

        return OwnerContext::withOwner(null, fn (): ?MembershipApplicationDetail => DB::transaction(function () use ($accountId, $applicationId): ?MembershipApplicationDetail {
            $application = $this->query()
                ->whereKey($applicationId)
                ->where('applicant_id', $accountId)
                ->lockForUpdate()
                ->first();

            if (! $application instanceof PackageMembershipApplication) {
                return null;
            }

            $this->cancelApplication->handle($application);

            return $this->find($applicationId);
        }));
    }

    public function approve(
        string $applicationId,
        string $reviewerAccountId,
        string $grantedRole,
        ?string $note = null,
    ): MembershipApplicationDetail {
        $application = $this->approveApplication->handle(
            $applicationId,
            $reviewerAccountId,
            $grantedRole,
            $note,
        );

        return $this->find((string) $application->getKey())
            ?? throw new RuntimeException('Reviewed membership application could not be reloaded.');
    }

    public function reject(
        string $applicationId,
        string $reviewerAccountId,
        ?string $note = null,
    ): MembershipApplicationDetail {
        $application = $this->rejectApplication->handle(
            $applicationId,
            $reviewerAccountId,
            $note,
        );

        return $this->find((string) $application->getKey())
            ?? throw new RuntimeException('Reviewed membership application could not be reloaded.');
    }

    /**
     * @return Builder<\App\Features\Membership\Models\MembershipApplication>
     */
    private function query(): Builder
    {
        $modelClass = MorphModelResolver::resolve('membership_application');

        return $modelClass::query();
    }
}
