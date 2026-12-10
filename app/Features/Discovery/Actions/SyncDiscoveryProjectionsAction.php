<?php

declare(strict_types=1);

namespace App\Features\Discovery\Actions;

use AIArmada\Addressing\Support\AddressingTableResolver;
use AIArmada\Engagement\Enums\BookmarkStatus;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use App\Features\Discovery\Models\DiscoveryProjectionOutboxEntry;
use App\Features\Discovery\Models\EventDiscoveryProjection;
use App\Features\Discovery\Models\EventOccurrenceDiscovery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use stdClass;

final readonly class SyncDiscoveryProjectionsAction
{
    /**
     * @var list<string>
     */
    private const array PUBLIC_PARENT_STATUSES = ['approved', 'pending', 'cancelled'];

    /**
     * @var list<string>
     */
    private const array PUBLIC_OCCURRENCE_STATUSES = ['scheduled', 'published', 'live', 'delayed', 'postponed', 'rescheduled', 'cancelled', 'completed'];

    /**
     * @var list<string>
     */
    private const array PUBLIC_VISIBILITIES = ['public', 'unlisted'];

    /**
     * @return array{processed: int, last_id: ?string}
     */
    public function backfillChunk(int $limit, ?string $afterId = null): array
    {
        $query = DB::table($this->eventsTable())->select('id')->orderBy('id');

        if ($afterId !== null) {
            $query->where('id', '>', $afterId);
        }

        $ids = $query->limit(max(1, $limit))->pluck('id')->map(static fn (mixed $id): string => (string) $id);

        foreach ($ids as $id) {
            $this->handle($id);
        }

        return [
            'processed' => $ids->count(),
            'last_id' => $ids->isEmpty() ? $afterId : $ids->last(),
        ];
    }

    public function sourceRevision(string $eventId): int
    {
        $event = DB::table($this->eventsTable())->where('id', $eventId)->first(['updated_at']);

        if (! $event instanceof stdClass) {
            return PHP_INT_MAX;
        }

        $revision = $this->revisionOf($event->updated_at ?? null);
        $latestOccurrence = DB::table($this->occurrencesTable())->where('event_id', $eventId)->max('updated_at');

        return max($revision, $this->revisionOf(is_string($latestOccurrence) ? $latestOccurrence : null));
    }

    public function enqueue(string $eventId): void
    {
        if (! Str::isUuid($eventId)) {
            return;
        }

        DB::transaction(function () use ($eventId): void {
            $this->lockEvent($eventId);

            $pending = DiscoveryProjectionOutboxEntry::query()
                ->where('event_id', $eventId)
                ->where('status', 'pending')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($pending !== null) {
                return;
            }

            DiscoveryProjectionOutboxEntry::query()->create([
                'id' => (string) Str::uuid(),
                'event_id' => $eventId,
                'revision' => $this->sourceRevision($eventId),
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => Carbon::now(),
            ]);
        });
    }

    public function handle(string $eventId): void
    {
        DB::transaction(function () use ($eventId): void {
            $this->lockEvent($eventId);
            $this->rebuild($eventId);
        });
    }

    private function lockEvent(string $eventId): void
    {
        DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['discovery:event:'.$eventId]);
    }

    private function rebuild(string $eventId): void
    {
        $eventsTable = $this->eventsTable();
        $event = DB::table($eventsTable)->where('id', $eventId)->first();

        if (! $event instanceof stdClass || ! $this->isPublicParent($event)) {
            $this->deleteProjections($eventId);

            return;
        }

        $occurrences = DB::table($this->occurrencesTable())
            ->where('event_id', $eventId)
            ->get()
            ->filter(fn (stdClass $occurrence): bool => in_array((string) $occurrence->status, self::PUBLIC_OCCURRENCE_STATUSES, true)
                && in_array((string) $occurrence->visibility, self::PUBLIC_VISIBILITIES, true))
            ->values();

        if ($occurrences->isEmpty()) {
            $this->deleteProjections($eventId);

            return;
        }

        $addressesTable = AddressingTableResolver::resolve('addresses');
        $addressesHaveLocation = Schema::hasColumn($addressesTable, 'location');

        [$venueId, $geoAddress] = $this->resolvedGeo($event);
        $institutionName = $this->nameForTable('institutions', $event->institution_id ?? null);
        $venueName = $this->nameForTable('venues', $venueId);

        $revision = $this->revisionOf($event->updated_at ?? null);

        foreach ($occurrences as $occurrence) {
            $revision = max($revision, $this->revisionOf($occurrence->updated_at ?? null));
        }

        $searchText = $this->searchText($event, $institutionName, $venueName, $occurrences);
        $keyPeople = $this->constrainedKeyPeople($eventId);

        EventDiscoveryProjection::query()->upsert([$this->encodeJsonFields([
            'event_id' => $eventId,
            'status' => (string) $event->status,
            'visibility' => (string) $event->visibility,
            'published_at' => $event->published_at ?? null,
            'effective_title' => (string) $event->title,
            'search_text' => $searchText,
            'title_search_text' => $this->titleSearchText($event, $occurrences),
            'institution_search_text' => $institutionName,
            'reference_search_text' => $this->referenceSearchText($eventId),
            'institution_id' => $event->institution_id ?? null,
            'default_venue_id' => $event->default_venue_id ?? null,
            'country_id' => $geoAddress?->country_id,
            'state_id' => $geoAddress?->state_id,
            'city_id' => $geoAddress?->city_id,
            'location_point' => null,
            'area_assignments' => $geoAddress !== null ? $this->areaAssignmentsFor((string) $geoAddress->id) : null,
            'delivery_mode' => $event->delivery_mode ?? null,
            'domain_term_ids' => $this->classificationIds($eventId, 'domain'),
            'discipline_term_ids' => $this->classificationIds($eventId, 'discipline'),
            'source_term_ids' => $this->classificationIds($eventId, 'source'),
            'issue_term_ids' => $this->classificationIds($eventId, 'issue'),
            'category_term_ids' => $this->classificationIds($eventId, 'event_category'),
            'language_codes' => $this->languageCodes($eventId),
            'speaker_person_ids' => $this->speakerPersonIds($eventId),
            'reference_ids' => $this->referenceIds($eventId),
            'venue_id' => $venueId,
            'genders' => $this->audienceValues($eventId, 'gender'),
            'age_groups' => $this->audienceValues($eventId, 'age_group'),
            'is_muslim_only' => $this->audienceValues($eventId, 'religion') !== [] && in_array('muslim_only', $this->audienceValues($eventId, 'religion'), true),
            'children_flags' => $this->childrenFlags($eventId),
            'has_event_url' => $this->hasLink($eventId, 'external'),
            'has_live_url' => $this->hasLink($eventId, 'streaming'),
            'person_in_charge_ids' => $this->rolePersonIds($eventId, 'person_in_charge'),
            'moderator_ids' => $this->rolePersonIds($eventId, 'moderator'),
            'imam_ids' => $this->rolePersonIds($eventId, 'imam'),
            'khatib_ids' => $this->rolePersonIds($eventId, 'khatib'),
            'bilal_ids' => $this->rolePersonIds($eventId, 'bilal'),
            'key_people_names' => $this->keyPeopleNames($keyPeople),
            'person_in_charge_names' => $this->keyPeopleNames($keyPeople, 'person_in_charge'),
            'reference_author_names' => $this->referenceAuthorNames($eventId),
            'key_people_roles' => $keyPeople->pluck('role_code')->filter(static fn (mixed $role): bool => is_string($role) && $role !== '')->unique()->values()->all(),
            'saves_count' => $this->savesCount($eventId),
            'revision' => $revision,
        ], ['area_assignments', 'domain_term_ids', 'discipline_term_ids', 'source_term_ids', 'issue_term_ids', 'category_term_ids', 'language_codes', 'speaker_person_ids', 'reference_ids', 'genders', 'age_groups', 'children_flags', 'person_in_charge_ids', 'moderator_ids', 'imam_ids', 'khatib_ids', 'bilal_ids', 'key_people_roles'])], ['event_id']);

        EventDiscoveryProjection::query()->whereKey($eventId)->update([
            'search_tsv' => DB::raw("to_tsvector('simple', coalesce(search_text, ''))"),
        ]);
        if ($addressesHaveLocation && $geoAddress !== null) {
            EventDiscoveryProjection::query()->whereKey($eventId)->update([
                'location_point' => DB::table($addressesTable)->select('location')->where('id', (string) $geoAddress->id)->limit(1),
            ]);
        }

        EventOccurrenceDiscovery::query()->where('event_id', $eventId)->delete();

        $rows = [];
        $points = [];

        foreach ($occurrences as $occurrence) {
            [$occurrenceVenueId, $occurrenceAddress] = $this->occurrenceGeo((string) $occurrence->id, $venueId, $geoAddress);
            $rows[] = $this->encodeJsonFields($this->occurrenceRow($event, $occurrence, $occurrenceVenueId, $occurrenceAddress, $revision), ['prayer_expressions', 'area_assignments']);

            if ($occurrenceAddress !== null) {
                $points[(string) $occurrence->id] = (string) $occurrenceAddress->id;
            }
        }

        if ($rows !== []) {
            EventOccurrenceDiscovery::query()->upsert($rows, ['occurrence_id']);

            if ($addressesHaveLocation) {
                foreach ($points as $occurrenceId => $addressId) {
                    EventOccurrenceDiscovery::query()->whereKey($occurrenceId)->update([
                        'location_point' => DB::table($addressesTable)->select('location')->where('id', $addressId)->limit(1),
                    ]);
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function occurrenceRow(stdClass $event, stdClass $occurrence, ?string $venueId, ?stdClass $geoAddress, int $eventRevision): array
    {
        $startsAt = $occurrence->starts_at ?? null;
        $endsAt = $occurrence->ends_at ?? null;

        return [
            'occurrence_id' => (string) $occurrence->id,
            'event_id' => (string) $event->id,
            'status' => (string) $occurrence->status,
            'visibility' => (string) $occurrence->visibility,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'effective_end_at' => $endsAt ?? $startsAt,
            'effective_title' => filled($occurrence->title ?? null) ? (string) $occurrence->title : (string) $event->title,
            'is_featured' => (bool) ($occurrence->is_featured ?? false),
            'delivery_mode' => $occurrence->delivery_mode ?? $event->delivery_mode ?? null,
            'timing_mode' => $occurrence->timing_mode ?? $event->timing_mode ?? null,
            'prayer_expressions' => $this->prayerExpressions((string) $event->id, (string) $occurrence->id),
            'venue_id' => $venueId,
            'country_id' => $geoAddress?->country_id,
            'state_id' => $geoAddress?->state_id,
            'city_id' => $geoAddress?->city_id,
            'area_assignments' => $geoAddress instanceof stdClass ? $this->areaAssignmentsFor((string) $geoAddress->id) : null,
            'revision' => max($eventRevision, $this->revisionOf($occurrence->updated_at ?? null)),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function encodeJsonFields(array $row, array $keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row)) {
                $row[$key] = $row[$key] === null ? null : json_encode($row[$key], JSON_THROW_ON_ERROR);
            }
        }

        return $row;
    }

    private function isPublicParent(stdClass $event): bool
    {
        return in_array((string) $event->status, self::PUBLIC_PARENT_STATUSES, true)
            && (string) $event->visibility === 'public'
            && ($event->published_at ?? null) !== null;
    }

    private function deleteProjections(string $eventId): void
    {
        EventOccurrenceDiscovery::query()->where('event_id', $eventId)->delete();
        EventDiscoveryProjection::query()->whereKey($eventId)->delete();
    }

    /**
     * @return array{0: ?string, 1: ?stdClass}
     */
    private function resolvedGeo(stdClass $event): array
    {
        $defaultVenueId = $event->default_venue_id ?? null;
        $primaryVenueId = $this->primaryLocationVenueId((string) $event->id);
        $venueId = filled($defaultVenueId) ? (string) $defaultVenueId : $primaryVenueId;

        if ($venueId !== null) {
            return [$venueId, $this->primaryAddressFor('venue', $venueId)];
        }

        $institutionId = $event->institution_id ?? null;

        return [null, filled($institutionId) ? $this->primaryAddressFor('institution', (string) $institutionId) : null];
    }

    /**
     * @return array{0: ?string, 1: ?stdClass}
     */
    private function occurrenceGeo(string $occurrenceId, ?string $eventVenueId, ?stdClass $eventGeoAddress): array
    {
        $occurrenceVenueId = $this->primaryLocationVenueIdForOccurrence($occurrenceId);

        if ($occurrenceVenueId !== null) {
            return [$occurrenceVenueId, $this->primaryAddressFor('venue', $occurrenceVenueId)];
        }

        if ($eventVenueId !== null) {
            return [$eventVenueId, $eventGeoAddress];
        }

        return [null, $eventGeoAddress];
    }

    private function primaryLocationVenueId(string $eventId): ?string
    {
        $row = DB::table($this->locationsTable())
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->where('location_role', 'primary')
            ->whereNotNull('venue_id')
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first(['venue_id']);

        return $row !== null ? (string) $row->venue_id : null;
    }

    private function primaryLocationVenueIdForOccurrence(string $occurrenceId): ?string
    {
        $row = DB::table($this->locationsTable())
            ->where('event_occurrence_id', $occurrenceId)
            ->whereNull('event_session_id')
            ->where('status', 'active')
            ->where('visibility', 'public')
            ->whereNotNull('venue_id')
            ->orderByRaw("case when location_role = 'primary' then 0 else 1 end")
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first(['venue_id']);

        return $row !== null ? (string) $row->venue_id : null;
    }

    private function primaryAddressFor(string $morphType, string $addressableId): ?stdClass
    {
        $addressesTable = AddressingTableResolver::resolve('addresses');

        $row = DB::table($addressesTable)
            ->join('addressables', 'addresses.id', '=', 'addressables.address_id')
            ->where('addressables.addressable_type', $morphType)
            ->where('addressables.addressable_id', $addressableId)
            ->orderByDesc('addressables.is_primary')
            ->orderBy('addressables.created_at')
            ->select('addresses.*')
            ->first();

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * @return array<string, list<string>>
     */
    private function areaAssignmentsFor(string $addressId): array
    {
        $assignmentsTable = AddressingTableResolver::resolve('address_area_assignments');

        $rows = DB::table($assignmentsTable)
            ->where('address_id', $addressId)
            ->where('is_primary', true)
            ->select('role', 'address_area_id')
            ->get();

        $grouped = [];

        foreach ($rows as $row) {
            $grouped[(string) $row->role][] = (string) $row->address_area_id;
        }

        return $grouped;
    }

    /**
     * @return list<string>
     */
    private function classificationIds(string $eventId, string $taxonomyCode): array
    {
        return array_values(DB::table($this->classificationsTable())
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->where('taxonomy_code', $taxonomyCode)
            ->orderBy('event_term_id')
            ->pluck('event_term_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @return list<string>
     */
    private function languageCodes(string $eventId): array
    {
        return array_values(DB::table($this->languagesTable())
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('language_code')
            ->filter(static fn (mixed $code): bool => is_string($code) && $code !== '')
            ->all());
    }

    /**
     * @return list<string>
     */
    private function speakerPersonIds(string $eventId): array
    {
        return $this->rolePersonIds($eventId, 'speaker');
    }

    /**
     * @return list<string>
     */
    private function rolePersonIds(string $eventId, string $roleCode): array
    {
        $involvementsTable = $this->involvementsTable();

        return array_values(DB::table($involvementsTable)
            ->join('persons', 'persons.id', '=', $involvementsTable.'.involveable_id')
            ->where($involvementsTable.'.event_id', $eventId)
            ->where($involvementsTable.'.involveable_type', 'person')
            ->where($involvementsTable.'.role_code', $roleCode)
            ->where($involvementsTable.'.status', 'active')
            ->where($involvementsTable.'.visibility', 'public')
            ->whereIn('persons.status', ['verified', 'pending'])
            ->whereNotNull($involvementsTable.'.involveable_id')
            ->orderBy($involvementsTable.'.involveable_id')
            ->pluck($involvementsTable.'.involveable_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->all());
    }

    /**
     * @return \Illuminate\Support\Collection<int, stdClass>
     */
    private function constrainedKeyPeople(string $eventId): \Illuminate\Support\Collection
    {
        $involvementsTable = $this->involvementsTable();

        return DB::table($involvementsTable)
            ->leftJoin('persons', 'persons.id', '=', $involvementsTable.'.involveable_id')
            ->where($involvementsTable.'.event_id', $eventId)
            ->where($involvementsTable.'.status', 'active')
            ->where($involvementsTable.'.visibility', 'public')
            ->where(function ($eligible) use ($involvementsTable): void {
                $eligible->whereNull($involvementsTable.'.involveable_id')
                    ->orWhere(function ($linked) use ($involvementsTable): void {
                        $linked->where($involvementsTable.'.involveable_type', 'person')
                            ->whereIn('persons.status', ['verified', 'pending']);
                    });
            })
            ->select(
                $involvementsTable.'.role_code',
                $involvementsTable.'.display_name',
                'persons.name as person_name',
                'persons.searchable_name as person_searchable_name',
            )
            ->get();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, stdClass>  $keyPeople
     */
    private function keyPeopleNames(\Illuminate\Support\Collection $keyPeople, ?string $roleCode = null): string
    {
        $names = [];

        foreach ($keyPeople as $row) {
            if ($roleCode !== null && (string) $row->role_code !== $roleCode) {
                continue;
            }

            foreach ([$row->display_name ?? null, $row->person_name ?? null, $row->person_searchable_name ?? null] as $name) {
                if (is_string($name) && $name !== '') {
                    $names[] = $name;
                }
            }
        }

        return implode(' ', $names);
    }

    /**
     * @return list<string>
     */
    private function audienceValues(string $eventId, string $audienceType): array
    {
        return array_values(DB::table($this->audiencesTable())
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->where('audience_type', $audienceType)
            ->orderBy('value')
            ->pluck('value')
            ->filter(static fn (mixed $value): bool => is_string($value) && $value !== '')
            ->unique()
            ->all());
    }

    /**
     * @return list<bool>
     */
    private function childrenFlags(string $eventId): array
    {
        return array_values(DB::table($this->audienceProfilesTable())
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->pluck('is_child_friendly')
            ->map(static fn (mixed $flag): bool => (bool) $flag)
            ->unique()
            ->all());
    }

    private function hasLink(string $eventId, string $linkType): bool
    {
        return DB::table($this->linksTable())
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->where('link_type', $linkType)
            ->where('url', '!=', '')
            ->exists();
    }

    /**
     * @return list<string>
     */
    private function referenceIds(string $eventId): array
    {
        $linkedIds = DB::table($this->eventReferencesTable())
            ->where('event_id', $eventId)
            ->where('referenceable_type', 'reference')
            ->pluck('referenceable_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->values()
            ->all();

        if ($linkedIds === []) {
            return [];
        }

        $references = $this->publicReferenceRows($linkedIds);
        $ids = $linkedIds;
        $frontier = array_values(array_filter($linkedIds, static fn (string $id): bool => ($references[$id]['record_kind'] ?? null) !== 'part' && isset($references[$id])));

        for ($depth = 0; $depth < 2 && $frontier !== []; $depth++) {
            $children = DB::table('references')
                ->whereIn('parent_id', $frontier)
                ->whereIn('status', ['verified', 'pending'])
                ->whereNotNull('published_at')
                ->pluck('record_kind', 'id')
                ->all();

            $childIds = array_map(static fn (mixed $id): string => (string) $id, array_keys($children));
            $ids = [...$ids, ...$childIds];

            $kindsById = array_map(static fn (mixed $kind): string => (string) $kind, $children);

            $frontier = array_values(array_filter($childIds, static fn (string $id): bool => ($kindsById[$id] ?? null) !== 'part'));
        }

        return array_values(array_unique(array_map(strval(...), $ids)));
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, array{parent_id: ?string, record_kind: ?string}>
     */
    private function publicReferenceRows(array $ids): array
    {
        $rows = DB::table('references')
            ->whereIn('id', $ids)
            ->whereIn('status', ['verified', 'pending'])
            ->whereNotNull('published_at')
            ->get(['id', 'parent_id', 'record_kind']);

        $indexed = [];

        foreach ($rows as $row) {
            $indexed[(string) $row->id] = [
                'parent_id' => $row->parent_id !== null ? (string) $row->parent_id : null,
                'record_kind' => $row->record_kind !== null ? (string) $row->record_kind : null,
            ];
        }

        return $indexed;
    }

    private function referenceAuthorNames(string $eventId): string
    {
        $linkedIds = DB::table($this->eventReferencesTable())
            ->where('event_id', $eventId)
            ->where('referenceable_type', 'reference')
            ->pluck('referenceable_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->values()
            ->all();

        if ($linkedIds === []) {
            return '';
        }

        $referenceIds = $linkedIds;
        $cursor = $linkedIds;

        for ($depth = 0; $depth < 10 && ! empty($cursor); $depth++) {
            $parentRows = DB::table('references')
                ->whereIn('id', $cursor)
                ->whereIn('status', ['verified', 'pending'])
                ->whereNotNull('published_at')
                ->pluck('parent_id', 'id');

            $parents = $parentRows->map(static fn (mixed $id): string => (string) $id)
                ->filter(static fn (string $id): bool => $id !== '')
                ->values()
                ->unique()
                ->reject(static fn (string $id): bool => in_array($id, $referenceIds, true))
                ->values()
                ->all();

            if ($parents === []) {
                break;
            }

            $referenceIds = [...$referenceIds, ...$parents];
            $cursor = $parents;
        }

        $contributorsTable = (string) config('references.database.tables.reference_contributors', 'reference_contributors');

        $names = DB::table($contributorsTable.' as contributor_link')
            ->join('persons', 'persons.id', '=', 'contributor_link.contributor_id')
            ->whereIn('contributor_link.reference_id', $referenceIds)
            ->where('contributor_link.role', 'author')
            ->where('contributor_link.contributor_type', 'person')
            ->select('persons.name', 'persons.searchable_name')
            ->get();

        $parts = [];

        foreach ($names as $name) {
            foreach ([$name->name ?? null, $name->searchable_name ?? null] as $part) {
                if (is_string($part) && $part !== '') {
                    $parts[] = $part;
                }
            }
        }

        return implode(' ', $parts);
    }

    private function savesCount(string $eventId): int
    {
        return Bookmark::query()
            ->where('bookmarkable_type', 'event')
            ->where('bookmarkable_id', $eventId)
            ->where('status', BookmarkStatus::Active->value)
            ->count();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function prayerExpressions(string $eventId, string $occurrenceId): array
    {
        $table = $this->timeExpressionsTable();

        $rows = DB::table($table)
            ->where('event_occurrence_id', $occurrenceId)
            ->whereNull('event_session_id')
            ->get();

        if ($rows->isEmpty()) {
            $rows = DB::table($table)
                ->where('event_id', $eventId)
                ->whereNull('event_occurrence_id')
                ->whereNull('event_session_id')
                ->get();
        }

        return array_values($rows->map(static fn (stdClass $row): array => [
            'time_mode' => $row->time_mode ?? null,
            'anchor_type' => $row->anchor_type ?? null,
            'anchor_code' => $row->anchor_code ?? null,
            'relation' => $row->relation ?? null,
            'offset_minutes' => isset($row->offset_minutes) ? (int) $row->offset_minutes : null,
            'display_label' => $row->display_label ?? null,
            'resolved_starts_at' => $row->resolved_starts_at ?? null,
            'resolved_ends_at' => $row->resolved_ends_at ?? null,
        ])->all());
    }

    /**
     * @param  list<string>  $occurrenceIds
     * @return list<string>
     */
    private function publicSessionTitles(array $occurrenceIds): array
    {
        if ($occurrenceIds === []) {
            return [];
        }

        return array_values(DB::table($this->sessionsTable())
            ->whereIn('event_occurrence_id', $occurrenceIds)
            ->whereIn('status', self::PUBLIC_OCCURRENCE_STATUSES)
            ->whereIn('visibility', self::PUBLIC_VISIBILITIES)
            ->whereNotNull('title')
            ->pluck('title')
            ->map(static fn (mixed $title): string => (string) $title)
            ->all());
    }

    /**
     * @param  iterable<stdClass>  $occurrences
     */
    private function titleSearchText(stdClass $event, iterable $occurrences): string
    {
        $parts = [(string) $event->title];
        $occurrenceIds = [];

        foreach ($occurrences as $occurrence) {
            $occurrenceIds[] = (string) $occurrence->id;

            if (filled($occurrence->title ?? null)) {
                $parts[] = (string) $occurrence->title;
            }
        }

        foreach ($this->publicSessionTitles($occurrenceIds) as $title) {
            $parts[] = $title;
        }

        return implode(' ', $parts);
    }

    private function referenceSearchText(string $eventId): string
    {
        $referenceIds = $this->referenceIds($eventId);
        $parts = [];

        if ($referenceIds !== []) {
            foreach (DB::table('references')->whereIn('id', $referenceIds)->pluck('title') as $title) {
                if (is_string($title) && $title !== '') {
                    $parts[] = $title;
                }
            }
        }

        $authors = $this->referenceAuthorNames($eventId);

        if ($authors !== '') {
            $parts[] = $authors;
        }

        return implode(' ', $parts);
    }

    /**
     * @param  iterable<stdClass>  $occurrences
     */
    private function searchText(stdClass $event, ?string $institutionName, ?string $venueName, iterable $occurrences): string
    {
        $parts = [(string) $event->title];

        if (filled($institutionName)) {
            $parts[] = $institutionName;
        }

        if (filled($venueName)) {
            $parts[] = $venueName;
        }

        $occurrenceIds = [];

        foreach ($occurrences as $occurrence) {
            $occurrenceIds[] = (string) $occurrence->id;

            if (filled($occurrence->title ?? null)) {
                $parts[] = (string) $occurrence->title;
            }
        }

        foreach ($this->publicSessionTitles($occurrenceIds) as $title) {
            $parts[] = $title;
        }

        $speakerIds = $this->speakerPersonIds((string) $event->id);

        if ($speakerIds !== []) {
            foreach (DB::table('persons')->whereIn('id', $speakerIds)->pluck('searchable_name') as $name) {
                if (is_string($name) && $name !== '') {
                    $parts[] = $name;
                }
            }
        }

        $referenceIds = $this->referenceIds((string) $event->id);

        if ($referenceIds !== []) {
            foreach (DB::table('references')->whereIn('id', $referenceIds)->pluck('title') as $title) {
                if (is_string($title) && $title !== '') {
                    $parts[] = $title;
                }
            }
        }

        return implode(' ', $parts);
    }

    private function nameForTable(string $table, mixed $id): ?string
    {
        if (! filled($id)) {
            return null;
        }

        $name = DB::table($table)->where('id', (string) $id)->value('name');

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function revisionOf(mixed $timestamp): int
    {
        if (! is_string($timestamp) || $timestamp === '') {
            return 0;
        }

        return ((int) Carbon::parse($timestamp)->valueOf()) * 1000;
    }

    private function eventsTable(): string
    {
        return (string) config('events.database.tables.events', 'events');
    }

    private function occurrencesTable(): string
    {
        return (string) config('events.database.tables.event_occurrences', 'event_occurrences');
    }

    private function sessionsTable(): string
    {
        return (string) config('events.database.tables.event_sessions', 'event_sessions');
    }

    private function locationsTable(): string
    {
        return (string) config('events.database.tables.event_locations', 'event_locations');
    }

    private function classificationsTable(): string
    {
        return (string) config('events.database.tables.event_classifications', 'event_classifications');
    }

    private function languagesTable(): string
    {
        return (string) config('events.database.tables.event_languages', 'event_languages');
    }

    private function involvementsTable(): string
    {
        return (string) config('events.database.tables.event_involvements', 'event_involvements');
    }

    private function eventReferencesTable(): string
    {
        return (string) config('events.database.tables.event_references', 'event_references');
    }

    private function timeExpressionsTable(): string
    {
        return (string) config('events.database.tables.event_time_expressions', 'event_time_expressions');
    }

    private function audiencesTable(): string
    {
        return (string) config('events.database.tables.event_audiences', 'event_audiences');
    }

    private function audienceProfilesTable(): string
    {
        return (string) config('events.database.tables.event_audience_profiles', 'event_audience_profiles');
    }

    private function linksTable(): string
    {
        return (string) config('events.database.tables.event_links', 'event_links');
    }
}
