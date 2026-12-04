<?php

namespace App\Features\Events\EntryPoints\Livewire\Pages;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use AIArmada\Engagement\Features\Counters\Actions\UpdateEngagementCountersAction;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Persons\Enums\AssignmentStatus;
use App\Features\Engagement\Api\EventEngagement;
use App\Features\Engagement\Api\EventGoingCommands;
use App\Features\Engagement\Api\EventSaveCommands;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Policies\PublicSchedulePolicy;
use App\Features\Events\Queries\PublicReferenceConstraint;
use App\Features\Events\Services\EventDetailPresenter;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Events\States\EventStatus\Approved;
use App\Features\Events\States\EventStatus\Cancelled;
use App\Features\Events\States\EventStatus\EventStatus;
use App\Features\Events\States\EventStatus\Pending;
use App\Features\Events\Support\PublicScheduleLeaf;
use App\Features\Events\Support\VenueAddressResolver;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Registration\Api\AttendanceCommands;
use App\Features\Registration\Api\AttendanceState;
use App\Features\Registration\Api\RegistrationLookup;
use App\Features\ShareTracking\Api\ShareTrackingContract;
use App\Models\User;
use App\Platform\Language\Models\Language;
use App\Platform\Models\MorphModelResolver;
use App\Shared\Auth\IntendedRedirect;
use App\Shared\Cache\SelectionCatalog;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Component;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property-read Collection<int, PublicScheduleLeaf> $scheduleLeaves
 * @property-read Collection<int, PublicScheduleLeaf> $siblingScheduleLeaves
 */
#[Layout('layouts.app')]
#[Title('Event Details')]
class Show extends Component
{
    /** @var array<string, bool> */
    private array $eventOwnership = [];

    protected bool $pageGraphLoaded = false;

    #[Locked]
    public Event $event;

    #[Locked]
    public bool $isSaved = false;

    #[Locked]
    public bool $isGoing = false;

    #[Locked]
    public bool $isCheckedIn = false;

    #[Locked]
    public bool $hasPass = false;

    #[Locked]
    public ?string $passId = null;

    #[Locked]
    public int $goingCount = 0;

    public int $registrationsCount = 0;

    /**
     * The date this event URL presents when it has exactly one public date.
     * Null for a multi-date event, which renders the listing instead.
     */
    #[Locked]
    public ?EventOccurrence $singleOccurrence = null;

    public function render(): View
    {
        $this->ensurePageGraph();
        $occurrence = $this->selectedOccurrence();

        if ($occurrence instanceof EventOccurrence) {
            return view('livewire.pages.events.occurrence', ['occurrence' => $occurrence]);
        }

        return view('livewire.pages.events.show');
    }

    public function mount(Event $event): void
    {
        $this->loadEventPage($event);
        $this->pageGraphLoaded = true;
    }

    public function hydrate(): void
    {
        $this->authorizeEventView($this->event);
        $this->event->unsetRelations();
        $this->hydrateEngagementScope();
        $this->syncEngagementStates();
    }

    protected function hydrateEngagementScope(): void
    {
        $occurrences = $this->event->occurrences();
        ($this->publicScheduleScope($this->event))($occurrences);
        $dates = $occurrences->limit(2)->get();
        $this->singleOccurrence = $dates->count() === 1 ? $dates->first() : null;
    }

    protected function ensurePageGraph(): void
    {
        if (! $this->pageGraphLoaded) {
            $this->reloadPageGraph();
            $this->pageGraphLoaded = true;
        }
    }

    protected function reloadPageGraph(): void
    {
        $this->loadEventPage($this->event);
    }

    protected function loadEventPage(Event $event): void
    {
        $this->authorizeEventView($event);
        $event->unsetRelations();
        $this->singleOccurrence = null;

        OwnerContext::withOwner(null, function () use ($event): void {
            $publicScheduleScope = $this->publicScheduleScope($event);
            $publicLocationScope = $this->publicLocationScope($event);
            $publicTicketScope = $this->publicTicketScope();
            $publicSeatMapScope = $this->publicSeatMapScope();
            $publicLinkScope = $this->publicLinkScope();
            $publicMaterialScope = $this->publicMaterialScope();
            $capacityRegistrationScope = $this->capacityRegistrationScope();

            $this->loadCapacityRegistrationTotals($event);
            $this->registrationsCount = $event->registrations_count;
            $event->load([
                'media',
                'primaryOrganizerInvolvement.involveable',
                'institution.media',
                'institution.addresses.country',
                'institution.addresses.state',
                'institution.addresses.city',
                'institution.addresses.areaAssignments.area',
                'institution.contactMethods',
                'venue.media',
                'venue.addresses.country',
                'venue.addresses.state',
                'venue.addresses.city',
                'venue.addresses.areaAssignments.area',
                'venue.contactMethods',
                'persons' => function (Relation $query) use ($event): void {
                    if (! $this->isEventOwner($event)) {
                        $query->where('event_involvements.visibility', 'public');
                    }
                },
                'persons.media',
                'persons.titleAssignments.title.category',
                'keyPeople.person.media',
                'keyPeople.person.titleAssignments.title.category',
                'classifications.term',
                'donationChannel.media',
                'accessPolicy',
                'series',
                'references' => function (Relation $query) use ($event): void {
                    if (! $this->isEventOwner($event)) {
                        app(PublicReferenceConstraint::class)->apply($query->getQuery());
                        $query->where(config('events.database.tables.event_references', 'event_references').'.visibility', 'public');
                    }

                    $query->with(['media', 'authors.titleAssignments.title.category', 'parentReference.authors.titleAssignments.title.category', 'parentReference.parentReference.authors.titleAssignments.title.category']);
                },
                'links' => $publicLinkScope,
                'materials' => $publicMaterialScope,
                'audiences',
                'audienceProfiles',
                'locations' => $publicLocationScope,
                'locations.venueSpace',
                'primaryLocation' => $publicLocationScope,
                'primaryLocation.venue',
                'primaryLocation.venue.media',
                'primaryLocationVenue.addresses.country',
                'primaryLocationVenue.addresses.state',
                'primaryLocationVenue.addresses.city',
                'primaryLocationVenue.addresses.areaAssignments.area',
                'primaryLocationVenue.contactMethods',
                'primaryLocation.venueSpace',
                'primaryOccurrence' => $publicScheduleScope,
                'displayOccurrence.media',
                'sessions' => function (Relation $query) use ($publicScheduleScope, $capacityRegistrationScope): void {
                    $publicScheduleScope($query);
                    $query
                        ->whereNull('event_occurrence_id')
                        ->withCount(['registrations' => $capacityRegistrationScope])
                        ->withSum(['registrations' => $capacityRegistrationScope], 'total_participants')
                        ->orderBy('sort_order')
                        ->orderBy('starts_at')
                        ->orderBy('created_at')
                        ->orderBy('id');
                },
                'occurrences' => function (Relation $query) use ($publicScheduleScope, $capacityRegistrationScope): void {
                    $publicScheduleScope($query);
                    $query
                        ->withCount(['registrations' => $capacityRegistrationScope])
                        ->withSum(['registrations' => $capacityRegistrationScope], 'total_participants')
                        // The listing and the "seterusnya" pointer both read the
                        // schedule in chronological order, so ordering belongs in
                        // the shared load rather than in each blade.
                        ->orderBy('starts_at')
                        ->orderBy('created_at')
                        ->orderBy('id');
                },
                'occurrences.media',
                'occurrences.sessions' => function (Relation $query) use ($publicScheduleScope, $capacityRegistrationScope): void {
                    $publicScheduleScope($query);
                    $query
                        ->withCount(['registrations' => $capacityRegistrationScope])
                        ->withSum(['registrations' => $capacityRegistrationScope], 'total_participants')
                        ->orderBy('sort_order')
                        ->orderBy('starts_at')
                        ->orderBy('created_at')
                        ->orderBy('id');
                },
                'occurrences.locations' => function (Relation $query) use ($publicLocationScope): void {
                    $publicLocationScope($query);
                    $query->whereNull('event_session_id');
                },
                'occurrences.locations.venue.media',
                'occurrences.locations.venueSpace',
                'occurrences.accessPolicies' => static function (Relation $query): void {
                    $query->whereNull('event_session_id');
                },
                'occurrences.ticketTypes' => $publicTicketScope,
                'occurrences.ticketTypes.seatingOptions.section',
                'occurrences.ticketTypes.inventoryLevels',
                'occurrences.seatMaps' => $publicSeatMapScope,
                'occurrences.seatMaps.sections',
                'occurrences.links' => $publicLinkScope,
                'occurrences.materials' => $publicMaterialScope,
                'occurrences.sessions.media',
                'occurrences.sessions.involvements' => function (Relation $query) use ($event): void {
                    if (! $this->isEventOwner($event)) {
                        $query->where('status', 'active');
                        $query->where('visibility', 'public');
                    }
                },
                'occurrences.sessions.involvements.involveable',
                'occurrences.sessions.timeExpressions',
                'occurrences.sessions.locations' => $publicLocationScope,
                'occurrences.sessions.locations.venueSpace',
                'occurrences.sessions.accessPolicies',
                'occurrences.sessions.ticketTypes' => $publicTicketScope,
                'occurrences.sessions.ticketTypes.seatingOptions.section',
                'occurrences.sessions.ticketTypes.inventoryLevels',
                'occurrences.sessions.seatMaps' => $publicSeatMapScope,
                'occurrences.sessions.seatMaps.sections',
                'occurrences.sessions.links' => $publicLinkScope,
                'occurrences.sessions.materials' => $publicMaterialScope,
                'occurrences.timeExpressions' => static function (Relation $query): void {
                    $query->whereNull('event_session_id');
                },
                'sessions.media',
                'sessions.involvements' => function (Relation $query) use ($event): void {
                    if (! $this->isEventOwner($event)) {
                        $query->where('status', 'active');
                        $query->where('visibility', 'public');
                    }
                },
                'sessions.involvements.involveable',
                'sessions.timeExpressions',
                'sessions.locations' => $publicLocationScope,
                'sessions.locations.venueSpace',
                'sessions.accessPolicies',
                'sessions.ticketTypes' => $publicTicketScope,
                'sessions.ticketTypes.seatingOptions.section',
                'sessions.ticketTypes.inventoryLevels',
                'sessions.seatMaps' => $publicSeatMapScope,
                'sessions.seatMaps.sections',
                'sessions.links' => $publicLinkScope,
                'sessions.materials' => $publicMaterialScope,
                'languages',
                'timeExpressions',
                'ticketTypes' => $publicTicketScope,
                'ticketTypes.seatingOptions.section',
                'ticketTypes.inventoryLevels',
                'seatMaps' => $publicSeatMapScope,
                'seatMaps.sections',
                'latestPublishedChangeAnnouncement.replacementEvent.media',
                'latestPublishedChangeAnnouncement.replacementEvent.institution.media',
                'latestPublishedChangeAnnouncement.replacementEvent.persons.media',
                'latestPublishedReplacementAnnouncement.replacementEvent.media',
                'latestPublishedReplacementAnnouncement.replacementEvent.institution.media',
                'latestPublishedReplacementAnnouncement.replacementEvent.persons.media',
                'publishedChangeAnnouncements.replacementEvent',
            ]);

            $locations = $event->occurrences->flatMap(fn (EventOccurrence $occurrence) => $occurrence->locations
                ->concat($occurrence->sessions->flatMap(fn ($session) => $session->locations)))
                ->concat($event->sessions->flatMap(fn ($session) => $session->locations));

            app(VenueAddressResolver::class)->prime(array_values($locations
                ->pluck('venue_id')
                ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
                ->unique()->all()));

            if ($involveable = $event->primaryOrganizerInvolvement?->involveable) {
                if ($involveable instanceof Institution) {
                    $involveable->loadMissing(['media', 'contactMethods']);
                } elseif ($involveable instanceof Person) {
                    $involveable->loadMissing(['media']);
                }
            }
        });

        $this->event = $event;
        $this->syncEngagementStates();

        // A majlis with exactly one public date has nothing to list, so the
        // event URL renders the date page itself. With two or more dates the
        // same component renders the listing below instead.
        $publicOccurrences = $event->occurrences;

        if ($publicOccurrences->count() === 1) {
            $single = $publicOccurrences->first();

            if ($single instanceof EventOccurrence) {
                $this->singleOccurrence = $single;
                $this->loadSelectedCommerce();
            }
        }
    }

    /**
     * Where engagement actions (save/going/check-in) return the reader after a
     * login round-trip. The date page overrides this so the reader lands back
     * on the date they were reading, not on the parent event.
     */
    protected function engagementReturnUrl(): string
    {
        return route('events.show', $this->event);
    }

    /**
     * Canonical selected-scope presenter. Children override
     * selectedOccurrence()/selectedSession() so the same boundary adapts to
     * the date and session pages.
     */
    #[Computed]
    public function detail(): EventDetailPresenter
    {
        return new EventDetailPresenter($this->event, $this->selectedOccurrence(), $this->selectedSession());
    }

    /**
     * Own poster and gallery first, then the shared parent gallery, so a
     * provided child visual is never hidden behind the parent-only set.
     *
     * @return array<int, array{url: string, thumb: string, alt: string}>
     */
    #[Computed]
    public function galleryImages(): array
    {
        $images = [];
        $imageCounter = 1;
        $seen = [];

        $collect = function (iterable $mediaItems) use (&$images, &$imageCounter, &$seen): void {
            foreach ($mediaItems as $media) {
                $key = (string) $media->getKey();

                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $images[] = $this->buildGalleryImagePayload(
                    $media,
                    __('Photo :number', ['number' => $imageCounter++])
                );
            }
        };

        $occurrence = $this->selectedOccurrence();

        if ($occurrence instanceof EventOccurrence) {
            $collect($occurrence->getMedia('poster'));
            $collect($occurrence->getMedia('gallery'));
        }

        $collect($this->event->getMedia('gallery'));

        return $images;
    }

    /**
     * Commerce and session detail for the selected date, plus its own people.
     * Session pages override this to a no-op and load the selected session
     * leaf (and its parent date commerce) instead.
     */
    protected function loadSelectedCommerce(): void
    {
        $occurrence = $this->selectedOccurrence();

        if (! $occurrence instanceof EventOccurrence) {
            return;
        }

        OwnerContext::withOwner(null, function () use ($occurrence): void {
            $occurrence->loadMissing([
                'classifications.term',
                'languages',
                'audiences',
                'audienceProfiles',
                'timeExpressions' => static function (Relation $query): void {
                    $query->whereNull('event_session_id');
                },
                'involvements' => $this->publicInvolvementScope(),
                'involvements.involveable' => $this->involveableEagerLoad(),
                'involvements.role',
                ...$this->sessionSubtreeRelations(),
                ...$this->commerceRelations(),
            ]);
        });
    }

    /**
     * @return array<int|string, mixed>
     */
    protected function sessionSubtreeRelations(): array
    {
        return [
            'sessions.media',
            'sessions.locations' => $this->publicLocationScope($this->event),
            'sessions.locations.venueSpace',
            'sessions.involvements' => $this->publicInvolvementScope(),
            'sessions.involvements.involveable' => $this->involveableEagerLoad(),
            'sessions.involvements.role',
        ];
    }

    protected function publicInvolvementScope(): \Closure
    {
        return static function (Relation $query): Relation {
            if ($query->getParent() instanceof EventOccurrence) {
                $query->whereNull('event_session_id');
            }

            return $query
                ->where('status', 'active')
                ->where('visibility', 'public');
        };
    }

    protected function involveableEagerLoad(): \Closure
    {
        return static function (MorphTo $relation): void {
            $relation->morphWith([
                Person::class => [
                    'titleAssignments' => fn (Relation $query) => $query
                        ->where('status', AssignmentStatus::Active)
                        ->with('title.category'),
                ],
            ]);
        };
    }

    /**
     * Owning-scope commerce for the selected leaf: tickets with seating and
     * stock, seat maps, links, materials, access policy and references.
     *
     * @return array<int|string, mixed>
     */
    protected function commerceRelations(): array
    {
        return [
            'ticketTypes' => $this->publicTicketScope(),
            'ticketTypes.seatingOptions',
            'ticketTypes.inventoryLevels',
            'seatMaps' => $this->publicSeatMapScope(),
            'seatMaps.sections',
            'links' => $this->publicLinkScope(),
            'materials' => $this->publicMaterialScope(),
            'accessPolicies' => static function (Relation $query): void {
                if ($query->getParent() instanceof EventOccurrence) {
                    $query->whereNull('event_session_id');
                }
            },
            'references' => function (Relation $query): void {
                if ($query->getParent() instanceof EventOccurrence) {
                    $query->whereNull('event_session_id');
                }

                $query->where('visibility', 'public')->orderBy('sort_order');
            },
            'references.referenceable' => function (MorphTo $relation): void {
                $relation->constrain([
                    MorphModelResolver::resolve('reference') => fn (Builder $query) => app(PublicReferenceConstraint::class)->apply($query)
                        ->with(['authors', 'parentReference']),
                ]);
            },
        ];
    }

    #[Computed]
    public function metaRobots(): string
    {
        return $this->isSearchIndexable($this->event) ? 'index, follow' : 'noindex, nofollow';
    }

    #[Computed]
    public function activeChangeNotice(): ?EventChangeAnnouncement
    {
        $notice = $this->event->latestPublishedChangeAnnouncement;

        return $notice instanceof EventChangeAnnouncement ? $notice : null;
    }

    /**
     * Resolve replacement chains to the latest event users should inspect.
     */
    #[Computed]
    public function replacementEvent(): ?Event
    {
        return $this->event->replacementLinkTarget();
    }

    public function replacementLinkTargetForAnnouncement(EventChangeAnnouncement $announcement): ?Event
    {
        return $this->event->replacementLinkTargetForAnnouncement($announcement);
    }

    #[Computed]
    public function isPostponedWithoutConfirmedTime(): bool
    {
        $session = $this->selectedSession();

        if ($session instanceof EventSession && in_array((string) $session->status, ['postponed', 'rescheduled'], true)) {
            return true;
        }

        $occurrence = $this->selectedOccurrence() ?? $this->event->primaryOccurrence;

        return $occurrence !== null
            && in_array((string) $occurrence->status, ['postponed', 'rescheduled'], true);
    }

    #[Computed]
    public function eventActionsDisabled(): bool
    {
        return $this->isCancelledStatus($this->event) || $this->isPostponedWithoutConfirmedTime();
    }

    public function registrationMode(): RegistrationMode
    {
        return $this->event->resolvedRegistrationMode();
    }

    public function selectedOccurrence(): ?EventOccurrence
    {
        return $this->singleOccurrence;
    }

    public function selectedSession(): ?EventSession
    {
        return null;
    }

    /** @return Collection<int, string> */
    #[Computed]
    public function languageLabels(): Collection
    {
        // A date submitted on its own carries its own language selection; only
        // fall back to the parent event when it has none of its own.
        $occurrence = $this->selectedOccurrence();

        if ($occurrence instanceof EventOccurrence && is_array($occurrence->metadata['public_submission'] ?? null)) {
            if (! $occurrence->relationLoaded('languages')) {
                return collect();
            }

            $ownCodes = $occurrence->languages
                ->pluck('language_code')
                ->filter(fn (mixed $code): bool => is_string($code) && $code !== '')
                ->unique()
                ->values();

            if ($ownCodes->isEmpty()) {
                return collect();
            }

            $ownLabels = app(SelectionCatalog::class)->languageLabelsForCodes(array_values($ownCodes->all()));

            return $ownCodes
                ->map(fn (string $code): string => $ownLabels[$code] ?? strtoupper($code))
                ->values();
        }

        // The public languages property always resolves to catalog Language
        // models (code/name/native) via the Event attribute override.
        $codes = $this->event->languages
            ->filter(fn (mixed $language): bool => $language instanceof Language)
            ->map(fn (Language $language): ?string => $language->code)
            ->filter(fn (mixed $code): bool => is_string($code) && $code !== '')
            ->unique()
            ->values()
            ->all();

        if ($codes === []) {
            return collect();
        }

        $labels = app(SelectionCatalog::class)->languageLabelsForCodes(array_values($codes));

        return collect($codes)
            ->map(fn (string $code): string => $labels[$code] ?? strtoupper($code))
            ->values();
    }

    /**
     * @return Collection<int|string, \Illuminate\Database\Eloquent\Collection<int, EventKeyPerson>>
     */
    #[Computed]
    public function keyPeopleByRole(): Collection
    {
        return collect($this->event->keyPeople
            ->filter(fn (EventKeyPerson $keyPerson): bool => $keyPerson->role_code !== EventKeyPersonRole::Speaker->value && $keyPerson->visibility === 'public')
            ->groupBy(fn (EventKeyPerson $keyPerson): string => (string) $keyPerson->role_code)
            ->sortKeys()
            ->all());
    }

    /**
     * Determine the event's temporal status for display purposes.
     */
    #[Computed]
    public function eventTimeStatus(): string
    {
        $now = UserDateTimeFormatter::userNow();
        // The show page has no selected scope (both selectors return null),
        // so the event window always applies.
        $startsAt = $this->event->starts_at;
        $endsAt = $this->effectiveEndsAt();

        if (! $startsAt instanceof CarbonInterface) {
            return 'upcoming';
        }

        if ($endsAt instanceof CarbonInterface && $now->greaterThan($endsAt)) {
            return 'past';
        }

        if ($startsAt->isPast() && (! $endsAt instanceof CarbonInterface || $now->lessThanOrEqualTo($endsAt))) {
            return 'happening_now';
        }

        if ($startsAt->isFuture() && $startsAt->diffInHours($now) <= 24) {
            return 'starting_soon';
        }

        return 'upcoming';
    }

    protected function effectiveEndsAt(): ?CarbonInterface
    {
        $selectedSession = $this->selectedSession();

        if ($selectedSession instanceof EventSession) {
            return $this->scopedEndsAt($selectedSession->starts_at, $selectedSession->ends_at);
        }

        $selectedOccurrence = $this->selectedOccurrence();

        if ($selectedOccurrence instanceof EventOccurrence) {
            return $this->scopedEndsAt($selectedOccurrence->starts_at, $selectedOccurrence->ends_at);
        }

        return $this->scopedEndsAt($this->event->starts_at, $this->event->ends_at);
    }

    /**
     * Scope window end with the historical two-hour fallback, so open-ended
     * schedules read as past once the fallback window has elapsed.
     */
    private function scopedEndsAt(mixed $startsAt, mixed $endsAt): ?CarbonInterface
    {
        if ($endsAt instanceof CarbonInterface) {
            return $endsAt;
        }

        if (! $startsAt instanceof Carbon && ! $startsAt instanceof CarbonImmutable) {
            return null;
        }

        return $startsAt->copy()->addHours(2);
    }

    /**
     * Render the event description as safe HTML.
     */
    #[Computed]
    public function descriptionHtml(): string
    {
        $description = $this->event->description;

        if (is_array($description)) {
            $html = $description['html'] ?? null;

            if (is_string($html) && $this->hasRenderableHtmlContent($html)) {
                return $html;
            }
        }

        $text = trim($this->event->description_text);

        return $text !== '' ? nl2br(e($text)) : '';
    }

    #[Computed]
    public function hasAboutContent(): bool
    {
        return trim((string) $this->event->summary) !== ''
            || $this->descriptionHtml() !== '';
    }

    /**
     * Every public date on the event, shaped as the same schedule cards used
     * by the public directory.
     *
     * @return Collection<int, PublicScheduleLeaf>
     */
    #[Computed]
    public function scheduleLeaves(): Collection
    {
        if (! $this->event->relationLoaded('occurrences')) {
            return collect();
        }

        $occurrences = $this->event->occurrences
            ->filter(fn (EventOccurrence $occurrence): bool => PublicSchedulePolicy::isPublicOccurrence($occurrence))
            ->values();

        if ($occurrences->isEmpty()) {
            return collect();
        }

        $venue = $this->event->venue;

        if ($venue instanceof Venue) {
            $venue->loadMissing('addresses.areaAssignments.area');
        }

        $reader = app(PublicScheduleDiscoveryService::class);

        return $occurrences
            ->map(fn (EventOccurrence $occurrence): PublicScheduleLeaf => $reader->leafFor(
                $this->event,
                $occurrence,
                $occurrence->sessions
                    ->filter(fn (EventSession $session): bool => PublicSchedulePolicy::isMeaningfulSession($session))
                    ->values(),
            ))
            ->values();
    }

    /**
     * Other public dates of the selected occurrence's own event.
     *
     * @return Collection<int, PublicScheduleLeaf>
     */
    #[Computed]
    public function siblingScheduleLeaves(): Collection
    {
        $selected = $this->selectedOccurrence();

        if (! $selected instanceof EventOccurrence) {
            return collect();
        }

        return $this->scheduleLeaves
            ->reject(fn (PublicScheduleLeaf $leaf): bool => $leaf->id() === (string) $selected->getKey())
            ->take(6)
            ->values();
    }

    private function hasRenderableHtmlContent(string $html): bool
    {
        $plainText = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plainText = str_replace("\u{00A0}", ' ', $plainText);
        $plainText = preg_replace('/\s+/u', '', $plainText) ?? trim($plainText);

        if ($plainText !== '') {
            return true;
        }

        return preg_match('/<(img|picture|figure|iframe|video|audio|embed|object|svg|canvas)\b/i', $html) === 1;
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function shareLinks(): array
    {
        return app(ShareTrackingContract::class)->redirectLinks(
            route('events.show', $this->event),
            trim($this->event->title.' - '.config('app.name')),
            $this->event->title,
        );
    }

    #[Renderless]
    public function toggleSave(?string $eventId = null): void
    {
        if ($eventId !== null && $eventId !== (string) $this->event->getKey()) {
            return;
        }

        $this->toggleEngagement('savedEvents', 'isSaved', 'saves_count');
    }

    #[Renderless]
    public function toggleGoing(?string $eventId = null): void
    {
        if ($eventId !== null && $eventId !== (string) $this->event->getKey()) {
            return;
        }

        $this->toggleEngagement('goingEvents', 'isGoing', 'going_count', 'goingCount', requiresActiveEvent: true);
    }

    public function checkIn(): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            $this->redirect(IntendedRedirect::loginUrl($this->engagementReturnUrl()), navigate: true);

            return;
        }

        if ($this->eventActionsDisabled()) {
            FilamentNotification::make()
                ->title(__('Tindakan ini ditutup kerana jadual majlis belum tersedia.'))
                ->warning()
                ->send();

            return;
        }

        $state = $this->resolveCheckInState($user);

        if (! $state['available']) {
            if (filled($state['reason'])) {
                FilamentNotification::make()
                    ->title((string) $state['reason'])
                    ->warning()
                    ->send();
            }

            return;
        }

        $checkinResult = app(AttendanceCommands::class)->recordSelfCheckIn(
            eventId: (string) $this->event->getKey(),
            userId: (string) $user->getKey(),
            registrationId: $state['registration_id'],
            method: $state['method'],
            request: request(),
        );

        if ($checkinResult['status'] === 'duplicate') {
            $this->isCheckedIn = true;

            FilamentNotification::make()
                ->title(__('Anda sudah check-in untuk majlis ini.'))
                ->success()
                ->send();

            return;
        }

        $this->isCheckedIn = true;
        unset($this->checkInState);

        FilamentNotification::make()
            ->title(__('Check-in berjaya direkodkan.'))
            ->success()
            ->send();
    }

    #[Computed]
    public function checkInOffered(): bool
    {
        if ($this->eventActionsDisabled()) {
            return false;
        }

        $checkInEnabled = data_get(
            is_array($this->event->metadata) ? $this->event->metadata : [],
            'registration.check_in_enabled',
        );

        return $checkInEnabled !== false;
    }

    /**
     * @return array{available: bool, reason: string|null}
     */
    #[Computed]
    public function checkInState(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [
                'available' => false,
                'reason' => __('Log masuk untuk check-in.'),
            ];
        }

        $state = $this->resolveCheckInState($user);

        return [
            'available' => $state['available'],
            'reason' => $state['reason'],
        ];
    }

    protected function toggleEngagement(string $relation, string $stateProperty, string $countColumn, ?string $countProperty = null, bool $requiresActiveEvent = false): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            $this->redirect(IntendedRedirect::loginUrl($this->engagementReturnUrl()), navigate: true);

            return;
        }

        if (! $this->isEngagementStatus($this->event) || $this->event->visibility !== EventVisibility::Public) {
            abort(403);
        }

        if ($requiresActiveEvent
            && ($this->eventActionsDisabled()
                || (! $this->{$stateProperty} && $this->event->goingWindow()->hasEndedAt(now())))) {
            FilamentNotification::make()
                ->title(__('Tindakan ini ditutup kerana jadual majlis belum tersedia.'))
                ->warning()
                ->send();

            return;
        }

        if ($this->{$stateProperty}) {
            $result = match ($relation) {
                'savedEvents' => $this->unsaveEventForUser($user),
                'goingEvents' => app(EventGoingCommands::class)->remove((string) $this->event->getKey(), (string) $user->getKey()),
                default => ['deleted' => false, $countColumn => max(0, (int) ($this->event->{$countColumn} ?? 0))],
            };

            $updatedCount = max(0, (int) ($result[$countColumn] ?? 0));

            if ($countProperty) {
                $this->{$countProperty} = $updatedCount;
            }

            $this->{$stateProperty} = false;
        } else {
            $result = match ($relation) {
                'savedEvents' => $this->saveEventForUser($user),
                'goingEvents' => app(EventGoingCommands::class)->mark((string) $this->event->getKey(), (string) $user->getKey()),
                default => ['status' => 'conflict', $countColumn => (int) ($this->event->{$countColumn} ?? 0)],
            };

            $updatedCount = max(0, (int) ($result[$countColumn] ?? 0));

            if ($countProperty) {
                $this->{$countProperty} = $updatedCount;
            }

            $this->{$stateProperty} = true;
        }
    }

    /**
     * @return array{saves_count: int}
     */
    protected function saveEventForUser(User $user): array
    {
        app(EventSaveCommands::class)->save((string) $this->event->getKey(), (string) $user->getKey());

        return ['saves_count' => app(UpdateEngagementCountersAction::class)->value($this->event, 'bookmarks')];
    }

    /**
     * @return array{saves_count: int}
     */
    protected function unsaveEventForUser(User $user): array
    {
        app(EventSaveCommands::class)->unsave((string) $this->event->getKey(), (string) $user->getKey());

        return ['saves_count' => app(UpdateEngagementCountersAction::class)->value($this->event, 'bookmarks')];
    }

    protected function syncEngagementStates(): void
    {
        $this->goingCount = Response::query()
            ->where('respondable_type', $this->event->getMorphClass())
            ->where('respondable_id', $this->event->getKey())
            ->where('response_type', 'going')
            ->active()
            ->count();

        $user = auth()->user();

        if (! $user instanceof User) {
            $this->isSaved = false;
            $this->isGoing = false;
            $this->isCheckedIn = false;
            $this->hasPass = false;
            $this->passId = null;

            return;
        }

        $this->isSaved = app(EventEngagement::class)->hasSavedEvent(
            (string) $user->getKey(),
            (string) $this->event->getKey(),
        );
        $this->isGoing = app(EventEngagement::class)->isGoingToEvent(
            (string) $user->getKey(),
            (string) $this->event->getKey(),
        );
        $this->isCheckedIn = app(RegistrationLookup::class)->hasCheckIn(
            (string) $this->event->getKey(),
            (string) $user->getKey(),
        );
        $pass = $this->event->passes()
            ->whereHas('holder', fn ($q) => $q->where('holder_type', $user->getMorphClass())->where('holder_id', $user->id))
            ->first();
        $this->hasPass = $pass !== null;
        $this->passId = $pass?->id;
    }

    /**
     * @return array{url: string, thumb: string, alt: string}
     */
    protected function buildGalleryImagePayload(Media $media, string $fallbackAlt): array
    {
        $fullImageUrl = $media->getAvailableUrl(['thumb']);
        $thumbnailUrl = $media->getAvailableUrl(['thumb']);

        return [
            'url' => $fullImageUrl !== '' ? $fullImageUrl : $media->getUrl(),
            'thumb' => $thumbnailUrl !== '' ? $thumbnailUrl : ($fullImageUrl !== '' ? $fullImageUrl : $media->getUrl()),
            'alt' => filled($media->name) ? (string) $media->name : $fallbackAlt,
        ];
    }

    /**
     * Shared reachability gate for the event page and its schedule children:
     * owners may always view their own events, everyone else needs a publicly
     * reachable public or unlisted event.
     */
    protected function authorizeEventView(Event $event): void
    {
        $isViewable = $event->isPubliclyReachable();
        $isOwner = $this->isEventOwner($event);

        if ($isOwner || ($isViewable && in_array($event->visibility, [EventVisibility::Public, EventVisibility::Unlisted], true))) {
            return;
        }

        abort(404);
    }

    protected function publicScheduleScope(Event $event): \Closure
    {
        return function (Relation $query) use ($event): void {
            if ($this->isEventOwner($event)) {
                return;
            }

            $query
                ->whereIn('status', Event::PUBLIC_SCHEDULE_STATUSES)
                ->whereIn('visibility', Event::PUBLIC_SCHEDULE_VISIBILITIES);
        };
    }

    protected function publicLocationScope(Event $event): \Closure
    {
        return function (Relation $query) use ($event): void {
            if ($query->getParent() instanceof EventOccurrence) {
                $query->whereNull('event_session_id');
            }

            if ($this->isEventOwner($event)) {
                return;
            }

            $query
                ->where('status', 'active')
                ->where('visibility', 'public');
        };
    }

    protected function publicTicketScope(): \Closure
    {
        return function (Relation $relation): void {
            $relation->getQuery()
                ->where('status', 'active')
                ->where('visibility', 'public')
                ->orderBy('sort_order')
                ->orderBy('name');
        };
    }

    protected function publicSeatMapScope(): \Closure
    {
        return function (Relation $relation): void {
            $relation->getQuery()
                ->where('status', 'active')
                ->orderBy('name');
        };
    }

    protected function publicLinkScope(): \Closure
    {
        return function (Relation $relation): void {
            if ($relation->getParent() instanceof EventOccurrence) {
                $relation->whereNull('event_session_id');
            }

            $relation->getQuery()
                ->where('visibility', 'public')
                ->orderBy('sort_order')
                ->orderBy('label');
        };
    }

    protected function publicMaterialScope(): \Closure
    {
        return function (Relation $relation): void {
            if ($relation->getParent() instanceof EventOccurrence) {
                $relation->whereNull('event_session_id');
            }

            $relation->getQuery()
                ->where('visibility', 'public')
                ->whereNotNull('url')
                ->orderBy('sort_order')
                ->orderBy('title');
        };
    }

    protected function loadCapacityRegistrationTotals(Event $event): void
    {
        $query = $event->registrations()->getQuery();
        ($this->capacityRegistrationScope())($query);

        $totals = $query->toBase()
            ->selectRaw('count(*) as registrations_count, sum(total_participants) as registrations_sum_total_participants')
            ->first();

        $event->setAttribute('registrations_count', (int) ($totals->registrations_count ?? 0));
        $event->setAttribute('registrations_sum_total_participants', $totals->registrations_sum_total_participants ?? null);
        $event->syncOriginalAttributes(['registrations_count', 'registrations_sum_total_participants']);
    }

    protected function capacityRegistrationScope(): \Closure
    {
        return static function (Builder $query): void {
            $query->whereIn(
                'status',
                config('events.lifecycle.registration.capacity_blocking_statuses', EventRegistration::CAPACITY_BLOCKING_STATUSES),
            );
        };
    }

    protected function isPubliclyVisibleStatus(Event $event): bool
    {
        $status = $event->status;

        if ($status instanceof EventStatus) {
            return $status->equals(Approved::class)
                || $status->equals(Pending::class)
                || $status->equals(Cancelled::class);
        }

        return in_array((string) $status, Event::PUBLIC_STATUSES, true);
    }

    protected function isEngagementStatus(Event $event): bool
    {
        $status = $event->status;

        if ($status instanceof EventStatus) {
            return $status->equals(Approved::class) || $status->equals(Pending::class);
        }

        return in_array((string) $status, Event::ENGAGEABLE_STATUSES, true);
    }

    protected function isSearchIndexable(Event $event): bool
    {
        if ($event->published_at === null || $event->visibility !== EventVisibility::Public || ! $event->hasOccurrences()) {
            return false;
        }

        $status = $event->status;

        if ($status instanceof EventStatus) {
            return $status->equals(Approved::class) || $status->equals(Cancelled::class);
        }

        return in_array((string) $status, ['approved', 'cancelled'], true);
    }

    protected function isCancelledStatus(Event $event): bool
    {
        $status = $event->status;

        if ($status instanceof EventStatus) {
            return $status->equals(Cancelled::class);
        }

        return (string) $status === 'cancelled';
    }

    /**
     * Determine whether the currently authenticated user submitted the event.
     * Event ownership itself is resolved by the package owner policy.
     */
    protected function isEventOwner(Event $event): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        $key = $event->getKey().':'.$user->getKey();

        return $this->eventOwnership[$key] ??= EventSubmission::where('event_id', $event->id)
            ->where('submitter_type', $user->getMorphClass())
            ->where('submitter_id', $user->id)
            ->exists();
    }

    /**
     * @return array{
     *   available: bool,
     *   reason: string|null,
     *   method: 'self_reported'|'registered_self_checkin',
     *   registration_id: string|null
     * }
     */
    protected function resolveCheckInState(User $user): array
    {
        return app(AttendanceState::class)->forUser(
            (string) $this->event->getKey(),
            (string) $user->getKey(),
        );
    }
}
