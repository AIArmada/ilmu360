<?php

declare(strict_types=1);

namespace App\Features\Registration\Actions;

use AIArmada\Events\Features\Registrations\Models\EventRegistrationAnswer;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationParticipant;
use App\Features\Registration\Api\EventRegistrationDeletion;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Features\Registration\Persistence\RegistrationWriter;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;
use SplMinHeap;

/**
 * Deletes event registrations followed by remaining event check-ins.
 *
 * Per-model deletion preserves the Registration and EventCheckin model hooks
 * that remove participant-owned and attendance-owned child records. The
 * Registration writer keeps each registration delete transactional.
 */
final readonly class DeleteEventRegistrationsAction implements EventRegistrationDeletion
{
    public function __construct(
        private RegistrationWriter $registrationWriter,
    ) {}

    public function assertEventRegistrationsCanBeDeleted(string $eventId): void
    {
        $registrationClass = MorphModelResolver::resolve('registration');
        $eventRegistrationIds = $registrationClass::query()
            ->where('event_id', $eventId)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $registrationId): string => (string) $registrationId)
            ->all();

        $this->leafFirstRegistrationIds($registrationClass, array_values($eventRegistrationIds));
    }

    public function deleteParticipantChildrenBeforeVendorCascade(string $registrationId): void
    {
        DB::transaction(function () use ($registrationId): void {
            $registrationClass = MorphModelResolver::resolve('registration');
            $registrationIds = $this->leafFirstRegistrationIds($registrationClass, [$registrationId]);

            foreach ($registrationIds as $descendantRegistrationId) {
                if ($descendantRegistrationId === $registrationId) {
                    continue;
                }

                $descendantRegistration = $registrationClass::query()
                    ->whereKey($descendantRegistrationId)
                    ->first();

                if ($descendantRegistration instanceof Registration
                    && $this->registrationWriter->delete($descendantRegistration) !== true) {
                    throw new LogicException('A descendant registration could not be deleted through the app model.');
                }
            }

            EventRegistrationParticipant::query()
                ->where('event_registration_id', $registrationId)
                ->eachById(function (EventRegistrationParticipant $participant): void {
                    EventRegistrationAnswer::query()
                        ->where('event_registration_participant_id', $participant->getKey())
                        ->eachById(function (EventRegistrationAnswer $answer): void {
                            $this->deleteDependent($answer);
                        });
                    EventCheckin::query()
                        ->where('event_registration_participant_id', $participant->getKey())
                        ->eachById(function (EventCheckin $attendance): void {
                            $this->deleteDependent($attendance);
                        });
                    $this->deleteDependent($participant);
                });
        });
    }

    public function deleteForEvent(string $eventId): void
    {
        DB::transaction(function () use ($eventId): void {
            $registrationClass = MorphModelResolver::resolve('registration');
            $eventRegistrationIds = $registrationClass::query()
                ->where('event_id', $eventId)
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn (mixed $registrationId): string => (string) $registrationId)
                ->all();
            $registrationIds = $this->leafFirstRegistrationIds($registrationClass, array_values($eventRegistrationIds));

            foreach ($registrationIds as $registrationId) {
                $registration = $registrationClass::query()
                    ->whereKey($registrationId)
                    ->first();

                if ($registration instanceof Registration && $this->registrationWriter->delete($registration) !== true) {
                    throw new LogicException('A registration could not be deleted through the app model.');
                }
            }

            $checkinClass = MorphModelResolver::resolve('checkin');

            $checkinClass::query()
                ->where('event_id', $eventId)
                ->eachById(function (Model $checkin): void {
                    $this->deleteDependent($checkin);
                });
        });
    }

    private function deleteDependent(Model $model): void
    {
        if ($model->delete() !== true) {
            throw new LogicException('A registration dependent could not be deleted.');
        }
    }

    /**
     * @param  class-string<Model>  $registrationClass
     * @param  list<string>  $rootRegistrationIds
     * @return list<string>
     */
    private function leafFirstRegistrationIds(string $registrationClass, array $rootRegistrationIds): array
    {
        /** @var array<string, true> $registrationIds */
        $registrationIds = [];

        /** @var list<string> $pendingRegistrationIds */
        $pendingRegistrationIds = array_values(array_unique($rootRegistrationIds));

        /** @var array<string, list<string>> $childrenByParentId */
        $childrenByParentId = [];

        /** @var array<string, string> $parentByChildId */
        $parentByChildId = [];

        while ($pendingRegistrationIds !== []) {
            $batch = array_slice($pendingRegistrationIds, -500);
            array_splice($pendingRegistrationIds, -count($batch));
            $batch = array_values(array_filter(array_unique($batch), static fn (string $id): bool => ! isset($registrationIds[$id])));

            if ($batch === []) {
                continue;
            }

            foreach ($batch as $registrationId) {
                $registrationIds[$registrationId] = true;
                $childrenByParentId[$registrationId] = [];
            }

            $parents = $registrationClass::query()
                ->whereKey($batch)
                ->pluck('event_id', 'id');
            $children = $registrationClass::query()
                ->whereIn('parent_registration_id', $batch)
                ->get(['id', 'event_id', 'parent_registration_id']);

            foreach ($children as $child) {
                $parentId = (string) $child->getAttribute('parent_registration_id');
                $childId = (string) $child->getKey();

                if (! $parents->has($parentId)) {
                    throw new LogicException('A registration with descendants could not be resolved.');
                }

                if ($child->getAttribute('event_id') !== $parents->get($parentId)) {
                    throw new LogicException('A child registration belongs to a different event than its parent.');
                }

                $childrenByParentId[$parentId][] = $childId;
                $parentByChildId[$childId] = $parentId;

                if (! isset($registrationIds[$childId])) {
                    $pendingRegistrationIds[] = $childId;
                }
            }
        }

        /** @var array<string, int> $remainingChildCount */
        $remainingChildCount = array_fill_keys(array_keys($registrationIds), 0);

        foreach ($childrenByParentId as $parentRegistrationId => $childRegistrationIds) {
            $remainingChildCount[$parentRegistrationId] = count($childRegistrationIds);
        }

        /** @var SplMinHeap<string> $readyRegistrationIds */
        $readyRegistrationIds = new SplMinHeap;

        foreach ($remainingChildCount as $registrationId => $childCount) {
            if ($childCount === 0) {
                $readyRegistrationIds->insert($registrationId);
            }
        }

        $leafFirstRegistrationIds = [];

        while (! $readyRegistrationIds->isEmpty()) {
            $registrationId = $readyRegistrationIds->extract();

            $leafFirstRegistrationIds[] = $registrationId;
            $parentRegistrationId = $parentByChildId[$registrationId] ?? null;

            if ($parentRegistrationId === null) {
                continue;
            }

            $remainingChildCount[$parentRegistrationId]--;

            if ($remainingChildCount[$parentRegistrationId] === 0) {
                $readyRegistrationIds->insert($parentRegistrationId);
            }
        }

        if (count($leafFirstRegistrationIds) !== count($registrationIds)) {
            throw new LogicException('A registration parent cycle prevents safe recursive deletion.');
        }

        return $leafFirstRegistrationIds;
    }
}
