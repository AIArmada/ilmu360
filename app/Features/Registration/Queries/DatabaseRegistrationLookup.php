<?php

declare(strict_types=1);

namespace App\Features\Registration\Queries;

use App\Features\Registration\Api\Data\CheckInSnapshot;
use App\Features\Registration\Api\Data\CheckInSourceFacts;
use App\Features\Registration\Api\Data\EventCheckInFacts;
use App\Features\Registration\Api\Data\EventRegistrationData;
use App\Features\Registration\Api\Data\RegistrationSnapshot;
use App\Features\Registration\Api\RegistrationLookup;
use App\Features\Registration\Api\RegistrationNotificationAudience;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final readonly class DatabaseRegistrationLookup implements RegistrationLookup, RegistrationNotificationAudience
{
    public function __construct(private RegistrationSnapshotProjector $snapshots) {}

    public function exists(string $registrationId): bool
    {
        return Str::isUuid($registrationId) && Registration::query()->whereKey($registrationId)->exists();
    }

    public function latestActiveForUser(string $eventId, string $userId): ?EventRegistrationData
    {
        if (! Str::isUuid($eventId) || ! Str::isUuid($userId)) {
            return null;
        }

        $registration = Registration::query()
            ->where('event_id', $eventId)
            ->where('registrant_type', (new User)->getMorphClass())
            ->where('registrant_id', $userId)
            ->active()
            ->latest('created_at')
            ->orderByDesc('id')
            ->first();

        if (! $registration instanceof Registration) {
            return null;
        }

        return new EventRegistrationData(
            id: (string) $registration->id,
            event_id: (string) $registration->event_id,
            user_id: $registration->registrant instanceof User ? (string) $registration->registrant->getKey() : null,
            name: $registration->resolvedName() ?? '',
            email: $registration->resolvedEmail(),
            phone: $registration->resolvedPhone(),
            status: $registration->statusValue(),
            created_at: $registration->created_at?->format(DATE_ATOM),
        );
    }

    public function hasCheckIn(string $eventId, string $attendeeId): bool
    {
        return Str::isUuid($eventId) && Str::isUuid($attendeeId) && EventCheckin::query()
            ->where('event_id', $eventId)
            ->where('attendee_type', (new User)->getMorphClass())
            ->where('attendee_id', $attendeeId)
            ->exists();
    }

    /**
     * @return list<string>
     */
    public function lockedCheckInIdsForRegistration(string $registrationId): array
    {
        if (! Str::isUuid($registrationId)) {
            return [];
        }

        return array_values(EventCheckin::query()
            ->where('event_registration_id', $registrationId)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function checkInSourceFacts(string $checkInId): ?CheckInSourceFacts
    {
        if (! Str::isUuid($checkInId)) {
            return null;
        }

        $checkIn = EventCheckin::query()->find($checkInId);

        if (! $checkIn instanceof EventCheckin) {
            return null;
        }

        $createdAt = $checkIn->getAttribute('created_at');

        return new CheckInSourceFacts(
            id: (string) $checkIn->getKey(),
            eventRegistrationId: $this->nullableString($checkIn->getAttribute('event_registration_id')),
            checkInSource: $this->nullableString($checkIn->getAttribute('check_in_source')),
            createdAt: $createdAt instanceof CarbonInterface ? $createdAt->toIso8601String() : null,
        );
    }

    /**
     * @return list<string>
     */
    public function activeRegistrantUserIds(string $eventId): array
    {
        if (! Str::isUuid($eventId)) {
            return [];
        }

        return array_values(Registration::query()
            ->where('event_id', $eventId)
            ->whereIn('status', [...self::ACTIVE_STATUSES, ...self::WAITLIST_STATUSES])
            ->where('registrant_type', (new User)->getMorphClass())
            ->whereNotNull('registrant_id')
            ->distinct()
            ->pluck('registrant_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function checkInFacts(string $checkInId): ?EventCheckInFacts
    {
        if (! Str::isUuid($checkInId)) {
            return null;
        }

        $checkIn = EventCheckin::query()->find($checkInId);

        if (! $checkIn instanceof EventCheckin) {
            return null;
        }

        $eventId = $checkIn->getAttribute('event_id');
        $userId = $checkIn->getAttribute('attendee_id');

        if ($checkIn->getAttribute('attendee_type') !== (new User)->getMorphClass() || ! is_string($eventId) || $eventId === '' || ! is_string($userId) || $userId === '') {
            return null;
        }

        return new EventCheckInFacts(
            id: (string) $checkIn->getKey(),
            eventId: $eventId,
            userId: $userId,
        );
    }

    /**
     * @return list<string>
     */
    public function registrationIdsForAccount(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(Registration::query()
            ->where('registrant_type', (new User)->getMorphClass())
            ->where('registrant_id', $accountId)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @return list<string>
     */
    public function checkInIdsForAccount(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(EventCheckin::query()
            ->where('attendee_type', (new User)->getMorphClass())
            ->where('attendee_id', $accountId)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @return list<string>
     */
    public function verifiedCheckInIdsForAccount(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(EventCheckin::query()
            ->where('verified_by_user_id', $accountId)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function findRegistration(string $registrationId): ?RegistrationSnapshot
    {
        if (! Str::isUuid($registrationId)) {
            return null;
        }

        $registration = Registration::query()->with('event')->find($registrationId);

        return $registration instanceof Registration ? $this->snapshots->registration($registration, true) : null;
    }

    public function findCheckIn(string $checkInId): ?CheckInSnapshot
    {
        if (! Str::isUuid($checkInId)) {
            return null;
        }

        $checkIn = EventCheckin::query()->with(['event', 'verifiedBy:id,name'])->find($checkInId);

        return $checkIn instanceof EventCheckin ? $this->snapshots->checkIn($checkIn) : null;
    }

    public function hasEarlierRegistrationActivity(
        string $actorId,
        string $actorType,
        \DateTimeInterface $before,
        string $exceptId,
    ): bool {
        if (! Str::isUuid($actorId) || ! Str::isUuid($exceptId)) {
            return false;
        }

        return Registration::query()
            ->where(function (Builder $query) use ($actorId, $actorType): void {
                $query->where('registrant_type', $actorType)
                    ->where('registrant_id', $actorId);
            })
            ->where('registered_at', '<', $before)
            ->whereKeyNot($exceptId)
            ->exists();
    }

    public function hasEarlierCheckInActivity(
        string $actorId,
        string $actorType,
        \DateTimeInterface $before,
        string $exceptId,
    ): bool {
        if (! Str::isUuid($actorId) || ! Str::isUuid($exceptId)) {
            return false;
        }

        return EventCheckin::query()
            ->where(function (Builder $query) use ($actorId, $actorType): void {
                $query->where(function (Builder $attendee) use ($actorId, $actorType): void {
                    $attendee->where('attendee_type', $actorType)
                        ->where('attendee_id', $actorId);
                })->orWhere('verified_by_user_id', $actorId);
            })
            ->where('checked_in_at', '<', $before)
            ->whereKeyNot($exceptId)
            ->exists();
    }

    /** @return list<RegistrationSnapshot> */
    public function registrationsForAccount(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(Registration::query()
            ->where('registrant_type', (new User)->getMorphClass())
            ->where('registrant_id', $accountId)
            ->with('event')
            ->latest()
            ->orderByDesc('id')
            ->lazy(100)
            ->map(fn (Registration $registration): RegistrationSnapshot => $this->snapshots->registration($registration))
            ->all());
    }

    /** @param list<string> $registrationIds
     * @return list<RegistrationSnapshot>
     */
    public function plannerRegistrationsForIds(array $registrationIds): array
    {
        $registrationIds = array_values(array_unique(array_filter($registrationIds, Str::isUuid(...))));
        $snapshots = [];

        foreach (array_chunk($registrationIds, 500) as $batch) {
            foreach (Registration::query()
                ->whereKey($batch)
                ->active()
                ->with(array_map(static fn (string $relation): string => 'event.'.$relation, $this->plannerEventRelations()))
                ->get() as $registration) {
                $snapshots[] = $this->snapshots->registration($registration);
            }
        }

        usort($snapshots, static fn (RegistrationSnapshot $a, RegistrationSnapshot $b): int => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);

        return $snapshots;
    }

    /** @return list<CheckInSnapshot> */
    public function checkInsForAccount(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(EventCheckin::query()
            ->where('attendee_type', (new User)->getMorphClass())
            ->where('attendee_id', $accountId)
            ->with(['event', 'verifiedBy:id,name'])
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id')
            ->lazy(100)
            ->map(fn (EventCheckin $checkIn): CheckInSnapshot => $this->snapshots->checkIn($checkIn))
            ->all());
    }

    /** @return list<CheckInSnapshot> */
    public function plannerCheckInsForAccount(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(EventCheckin::query()
            ->where('attendee_type', (new User)->getMorphClass())
            ->where('attendee_id', $accountId)
            ->with([...array_map(static fn (string $relation): string => 'event.'.$relation, $this->plannerEventRelations()), 'verifiedBy:id,name'])
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id')
            ->lazy(100)
            ->map(fn (EventCheckin $checkIn): CheckInSnapshot => $this->snapshots->checkIn($checkIn))
            ->all());
    }

    /**
     * @return list<string>
     */
    public function confirmedRegistrationIdsForAccount(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(Registration::query()
            ->where('registrant_type', (new User)->getMorphClass())
            ->where('registrant_id', $accountId)
            ->where('status', 'confirmed')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @return list<string>
     */
    public function checkInTransitionIdsForAccount(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(EventCheckin::query()
            ->where('attendee_type', (new User)->getMorphClass())
            ->where('attendee_id', $accountId)
            ->where('attendance_type', 'check_in')
            ->whereNotNull('checked_in_at')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function plannerRegistrationPage(string $accountId, int $page, int $perPage): array
    {
        if (! Str::isUuid($accountId)) {
            return ['items' => [], 'total' => 0];
        }

        $registration = new Registration;
        $table = $registration->getTable();
        $event = $registration->event()->getRelated();
        $start = app(\App\Features\Events\Api\EventScheduleSql::class)->plannerStartsAtSql($event->getTable());
        $registrations = Registration::query()
            ->where('registrant_type', (new User)->getMorphClass())
            ->where('registrant_id', $accountId)
            ->active();
        $events = $event->newQuery()
            ->whereIn('id', (clone $registrations)->select('event_id'))
            ->whereNotNull('title')
            ->select('id as planner_event_id')
            ->selectSub('select '.$start, 'planner_starts_at');
        $now = now('UTC');

        $rows = $registrations
            ->joinSub($events, 'planner_events', 'planner_events.planner_event_id', '=', $table.'.event_id')
            ->select($table.'.*')
            ->with(array_map(static fn (string $relation): string => 'event.'.$relation, $this->plannerEventRelations()))
            ->orderByRaw('case when planner_starts_at >= ? then 0 when planner_starts_at is not null then 1 else 2 end', [$now])
            ->orderByRaw('case when planner_starts_at >= ? then planner_starts_at end asc', [$now])
            ->orderByRaw('case when planner_starts_at < ? then planner_starts_at end desc', [$now])
            ->orderByDesc($table.'.created_at')
            ->orderByDesc($table.'.id')
            ->paginate(clamp($perPage, 1, 100), [$table.'.*'], 'registered_page', max(1, $page));

        return [
            'items' => array_values(array_map(fn (Registration $row): RegistrationSnapshot => $this->snapshots->registration($row), $rows->items())),
            'total' => $rows->total(),
        ];
    }

    public function plannerCheckInPage(string $accountId, int $page, int $perPage): array
    {
        if (! Str::isUuid($accountId)) {
            return ['items' => [], 'total' => 0];
        }

        $rows = EventCheckin::query()
            ->where('attendee_type', (new User)->getMorphClass())
            ->where('attendee_id', $accountId)
            ->with([...array_map(static fn (string $relation): string => 'event.'.$relation, $this->plannerEventRelations()), 'verifiedBy:id,name'])
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id')
            ->paginate(clamp($perPage, 1, 100), ['*'], 'checkins_page', max(1, $page));

        return [
            'items' => array_values(array_map($this->snapshots->checkIn(...), $rows->items())),
            'total' => $rows->total(),
        ];
    }

    public function confirmedRegistrationIdsIterator(string $accountId): iterable
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        foreach (Registration::query()->where('registrant_type', (new User)->getMorphClass())
            ->where('registrant_id', $accountId)->where('status', 'confirmed')->select('id')->lazyById(500) as $row) {
            yield (string) $row->getKey();
        }
    }

    public function checkInTransitionIdsIterator(string $accountId): iterable
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        foreach (EventCheckin::query()->where('attendee_type', (new User)->getMorphClass())
            ->where('attendee_id', $accountId)->where('attendance_type', 'check_in')
            ->whereNotNull('checked_in_at')->select('id')->lazyById(500) as $row) {
            yield (string) $row->getKey();
        }
    }

    /**
     * @return list<string>
     */
    private function plannerEventRelations(): array
    {
        return ['media', 'institution', 'institution.media', 'venue'];
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
