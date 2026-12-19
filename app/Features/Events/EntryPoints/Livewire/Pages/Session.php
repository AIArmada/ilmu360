<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Livewire\Pages;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use App\Features\Events\Models\Event;
use App\Features\Events\Policies\PublicSchedulePolicy;
use App\Features\Events\Queries\PublicScheduleDetailResolver;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Institutions\Models\Institution;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;

#[Layout('layouts.public')]
#[Title('Maklumat Sesi')]
class Session extends Occurrence
{
    #[Locked]
    public EventSession $session;

    public function mount(Event $event, string $occurrenceSlug = '', string $sessionSlug = ''): void
    {
        $this->loadOccurrencePage($event, $occurrenceSlug);
        $this->loadSessionPage($sessionSlug);
        $this->pageGraphLoaded = true;
    }

    protected function hydrateEngagementScope(): void
    {
        parent::hydrateEngagementScope();
        $session = $this->occurrence->sessions()->whereKey($this->session->getKey())->firstOrFail();
        abort_unless(PublicSchedulePolicy::isMeaningfulSession($session), 404);
        $this->session = $session;
    }

    protected function reloadPageGraph(): void
    {
        $sessionId = (string) $this->session->getKey();
        parent::reloadPageGraph();
        $this->loadSessionPage('', $sessionId);
    }

    private function loadSessionPage(string $sessionSlug, ?string $sessionId = null): void
    {
        $session = $sessionId === null
            ? app(PublicScheduleDetailResolver::class)->session($this->occurrence, $sessionSlug)
            : $this->occurrence->sessions->firstWhere('id', $sessionId);

        if (! $session instanceof EventSession || ! PublicSchedulePolicy::isMeaningfulSession($session)) {
            abort(404);
        }

        OwnerContext::withOwner(null, function () use ($session): void {
            $session->loadMissing([
                'media',
                'locations' => $this->publicLocationScope($this->event),
                'locations.venueSpace',
                'locations.locationable' => static function (MorphTo $relation): void {
                    $relation->morphWith([
                        Institution::class => ['names', 'addresses.areaAssignments.area'],
                    ]);
                },
                'involvements' => $this->publicInvolvementScope(),
                'involvements.involveable' => $this->involveableEagerLoad(),
                'involvements.role',
                ...$this->commerceRelations(),
            ]);

            $this->occurrence->loadMissing([
                'classifications.term',
                'languages',
                'audiences',
                'audienceProfiles',
                'timeExpressions' => static function (Relation $query): void {
                    $query->whereNull('event_session_id');
                },
                ...$this->commerceRelations(),
            ]);

            // The selected session's own locations load after the first
            // hydration pass, so their venues need the same application-side
            // hydration as the rest of the schedule graph.
            app(PublicScheduleDiscoveryService::class)->primeOccurrencePageVenueAddresses($this->event);
        });

        $this->session = $session;
    }

    public function selectedSession(): ?EventSession
    {
        return $this->session ?? null;
    }

    /**
     * Session pages pay for the session leaf plus its parent date commerce;
     * sibling sessions never widen the budget.
     */
    protected function loadSelectedCommerce(): void
    {
        // Intentionally empty: commerce loads for the selected session and its
        // parent date in mount().
    }

    public function render(): View
    {
        $this->ensurePageGraph();

        return view('livewire.pages.events.session');
    }

    #[Computed]
    public function descriptionHtml(): string
    {
        $description = trim((string) ($this->selectedSession()->description ?? ''));

        return $description !== '' ? nl2br(e($description)) : parent::descriptionHtml();
    }

    /**
     * Own poster and gallery first, then the parent date and event visuals.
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

        $session = $this->selectedSession();

        if ($session instanceof EventSession) {
            $collect($session->getMedia('poster'));
            $collect($session->getMedia('gallery'));
        }

        $occurrence = $this->selectedOccurrence();

        if ($occurrence instanceof EventOccurrence) {
            $collect($occurrence->getMedia('poster'));
            $collect($occurrence->getMedia('gallery'));
        }

        $collect($this->event->getMedia('gallery'));

        return $images;
    }

    #[Computed]
    public function hasAboutContent(): bool
    {
        return filled($this->selectedSession()?->summary) || $this->descriptionHtml() !== '';
    }
}
