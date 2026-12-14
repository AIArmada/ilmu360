<?php

declare(strict_types=1);

namespace App\Features\Places\Actions\Venues;

use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Places\Api\Enums\VenueType;
use App\Features\Places\Models\Venue;
use App\Platform\Models\MorphModelResolver;
use BackedEnum;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Create or update a venue through the owning Directory feature.
 */
final readonly class SaveVenueAction
{
    use AsAction;

    public function __construct(
        private GenerateVenueSlugAction $generateVenueSlugAction,
        private SyncVenueMediaAction $syncVenueMedia,
        private SyncVenueFacilitiesAction $syncVenueFacilities,
        private SyncVenueRelationsAction $syncVenueRelations,
        private DiscoveryProjectionSync $projections,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Venue $venue = null): Venue
    {
        return DB::transaction(function () use ($data, $venue): Venue {
            $creating = ! $venue instanceof Venue;
            $venue ??= new Venue;

            if (! $creating) {
                MorphModelResolver::assert($venue, 'venue');
                $venue = $venue->newQuery()->whereKey($venue->getKey())->lockForUpdate()->firstOrFail();
            }

            $address = is_array($data['address'] ?? null) ? $data['address'] : [];

            $status = array_key_exists('status', $data) ? (string) $data['status'] : ($creating ? 'verified' : (string) $venue->getAttribute('status'));

            if (! in_array($status, ['pending', 'verified', 'rejected', 'inactive'], true)) {
                throw new InvalidArgumentException('Invalid venue status.');
            }

            $venue->fill([
                'name' => $this->normalizeRequiredString($data['name'] ?? $venue->getAttribute('name'), 'Venue'),
                'venue_type' => array_key_exists('type', $data)
                    ? $this->normalizeVenueType($data['type'] ?? null)
                    : $this->normalizeVenueType($venue->getAttribute('venue_type')),
                'description' => array_key_exists('description', $data) ? $data['description'] : $venue->getAttribute('description'),
                'status' => $status,
                'visibility' => array_key_exists('visibility', $data) ? (string) $data['visibility'] : ($creating ? 'public' : (string) ($venue->getAttribute('visibility') ?? 'public')),
            ]);

            if ($creating) {
                $venue->setAttribute('slug', $this->generateVenueSlugAction->handle((string) $venue->getAttribute('name'), $address));
            }

            if (! $venue->save()) {
                throw new RuntimeException('Venue was not saved.');
            }

            $relationPayload = Arr::only($data, ['address', 'contactMethods', 'social_media']);

            if (array_key_exists('socialMedia', $data) && ! array_key_exists('social_media', $relationPayload)) {
                $relationPayload['social_media'] = $data['socialMedia'];
            }

            if (array_key_exists('socialProfiles', $data) && ! array_key_exists('social_media', $relationPayload)) {
                $relationPayload['social_media'] = $data['socialProfiles'];
            }

            $this->syncVenueRelations->handle($venue, $relationPayload);
            $this->syncVenueFacilities($venue, $data);

            if ($this->containsMediaPayload($data)) {
                $this->syncVenueMedia->handle($venue, $data);
            }

            // Slug was calculated before the address was linked; re-sync now that
            // the address exists.
            if ($creating) {
                $venue = $venue->fresh(['addresses']) ?? $venue;
                $venue->setAttribute('slug', $this->generateVenueSlugAction->forVenue($venue));
                if (! $venue->saveQuietly()) {
                    throw new RuntimeException('Venue slug was not saved.');
                }
            }

            $linkedEventIds = DB::table((string) config('events.database.tables.events', 'events'))
                ->where('default_venue_id', (string) $venue->getKey())
                ->pluck('id')
                ->merge(DB::table((string) config('events.database.tables.event_locations', 'event_locations'))
                    ->where('venue_id', (string) $venue->getKey())
                    ->pluck('event_id'))
                ->unique();

            foreach ($linkedEventIds as $linkedEventId) {
                $this->projections->enqueueEvent((string) $linkedEventId);
            }

            return $venue->fresh([
                'addresses',
                'contactMethods',
                'socialProfiles',
                'media',
            ]) ?? $venue;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function containsMediaPayload(array $data): bool
    {
        return ($data['clear_main'] ?? false) === true
            || ($data['clear_cover'] ?? false) === true
            || ($data['clear_gallery'] ?? false) === true
            || ($data['main'] ?? null) instanceof UploadedFile
            || ($data['cover'] ?? null) instanceof UploadedFile
            || is_array($data['gallery'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncVenueFacilities(Venue $venue, array $data): void
    {
        if (! array_key_exists('facilities', $data)) {
            return;
        }

        $codes = $data['facilities'];

        $codes ??= [];

        if (! is_array($codes)) {
            return;
        }

        $codes = array_values(array_unique(array_filter(
            array_map(static fn (mixed $code): mixed => is_string($code) ? trim($code) : $code, $codes),
            static fn (mixed $code): bool => is_string($code) && trim($code) !== '',
        )));

        $this->syncVenueFacilities->handle(
            $venue,
            array_map(static fn (string $code): array => ['code' => $code], $codes),
        );
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function normalizeRequiredString(mixed $value, string $fallback): string
    {
        $normalized = $this->normalizeOptionalString($value);

        return $normalized ?? $fallback;
    }

    private function normalizeVenueType(mixed $value): string
    {
        if ($value instanceof VenueType) {
            return $value->value;
        }

        if ($value instanceof BackedEnum) {
            return is_string($value->value) ? $value->value : VenueType::Dewan->value;
        }

        if (is_string($value) && VenueType::tryFrom($value) instanceof VenueType) {
            return $value;
        }

        return VenueType::Dewan->value;
    }
}
