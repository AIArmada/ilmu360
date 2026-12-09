<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Actions\SyncEventLanguagesAction as PackageSyncEventLanguagesAction;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventLanguage;
use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Events\Support\EventModel;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Owns the event-level event_languages rows while Language/languageables stay
 * a shared catalog outside feature ownership.
 */
final readonly class SyncEventLanguagesAction
{
    public function __construct(
        private PackageSyncEventLanguagesAction $sync,
        private PublicListingsCacheInvalidator $listings,
        private DiscoveryProjectionSync $projections,
    ) {}

    /**
     * @param  array<int, string>|string  $languages
     * @return array{before: list<array{id: string, name: string, code: string}>, after: list<array{id: string, name: string, code: string}>}
     */
    public function handle(string $eventId, array|string $languages): array
    {
        $languageIds = is_array($languages) ? $languages : [$languages];

        foreach ($languageIds as $languageId) {
            if (! is_string($languageId) || ! Str::isUuid($languageId)) {
                throw ValidationException::withMessages(['languages' => 'Select valid languages.']);
            }
        }

        $languageIds = array_values(array_unique($languageIds));

        return DB::transaction(function () use ($eventId, $languageIds): array {
            $event = EventModel::query('event')->withoutOwnerScope()->whereKey($eventId)->lockForUpdate()->firstOrFail();
            if (! $event instanceof Event) {
                throw new RuntimeException('A package event model is required.');
            }

            $languageCodes = EventModel::languageCodesForIds($languageIds);

            if (count($languageCodes) !== count($languageIds)) {
                throw ValidationException::withMessages(['languages' => 'One or more selected languages are unavailable.']);
            }

            $before = $this->languageDiff($eventId);

            OwnerContext::withOwner($event->getRelationValue('owner'), fn (): int => $this->sync->handle(
                $event,
                $languageCodes,
                metadata: ['source' => 'commerce_languages'],
            ));

            $after = $this->languageDiff($eventId);

            if ($after !== $before) {
                $this->listings->bustMajlisListing();
                $this->projections->enqueueEvent($eventId);
            }

            return [
                'before' => $before,
                'after' => $after,
            ];
        });
    }

    /**
     * @return list<array{id: string, name: string, code: string}>
     */
    private function languageDiff(string $eventId): array
    {
        return array_values($this->resolvedLanguages($eventId)
            ->map(fn (Model $language): array => [
                'id' => (string) $language->getKey(),
                'name' => (string) $language->getAttribute('name'),
                'code' => (string) $language->getAttribute('code'),
            ])
            ->all());
    }

    /**
     * @return Collection<int, Model>
     */
    private function resolvedLanguages(string $eventId): Collection
    {
        $languageCodes = OwnerContext::withOwner(null, fn (): Collection => EventLanguage::query()
            ->withoutOwnerScope()
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('language_code')
            ->filter(fn (mixed $languageCode): bool => is_string($languageCode) && $languageCode !== '')
            ->values());

        if ($languageCodes->isEmpty()) {
            return collect();
        }

        $languageClass = MorphModelResolver::resolve('language');

        /** @var Collection<string, Model> $languagesByCode */
        $languagesByCode = $languageClass::query()
            ->whereIn('code', $languageCodes->all())
            ->get()
            ->keyBy(fn (Model $language): string => (string) $language->getAttribute('code'));

        return $languageCodes
            ->map(fn (string $languageCode): ?Model => $languagesByCode->get($languageCode))
            ->filter(fn (mixed $language): bool => $language instanceof Model)
            ->values();
    }
}
