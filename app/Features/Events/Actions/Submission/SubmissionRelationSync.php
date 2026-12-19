<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Submission;

use AIArmada\Events\Features\Catalog\Actions\SyncEventReferencesAction;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use App\Features\Events\Api\SubmissionValues;
use App\Features\Events\Queries\PublicReferenceConstraint;
use App\Features\Events\Support\EventModel;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Relation-mapping helpers shared by the new-event and session persistence
 * paths. Both flows normalize person IDs, key-people rows, and reference
 * input identically; event writes stay event-scoped and session writes stay
 * session-scoped.
 */
final readonly class SubmissionRelationSync
{
    public function __construct(
        private PublicReferenceConstraint $references,
        private SyncEventReferencesAction $referenceSync,
    ) {}

    /** @param array<string, mixed> $state */
    public function assertCatalogSelectionsAreAvailable(array $state, string $validationKeyPrefix): void
    {
        $languageIds = $state['languages'] ?? [];
        $referenceIds = $state['references'] ?? [];
        $errors = [];

        if ($languageIds !== [] && array_diff($languageIds, EventModel::query('language')->whereIn('id', $languageIds)->pluck('id')->all()) !== []) {
            $errors[SubmissionValues::prefixedKey('languages', $validationKeyPrefix)] = __('The selected language is invalid.');
        }

        if ($referenceIds !== [] && array_diff($referenceIds, $this->references->apply(EventModel::query('reference'))->whereIn('references.id', $referenceIds)->pluck('references.id')->all()) !== []) {
            $errors[SubmissionValues::prefixedKey('references', $validationKeyPrefix)] = __('The selected reference is unavailable.');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<string|int|mixed>  $personIds
     * @return list<string>
     */
    public function normalizePersonIds(array $personIds): array
    {
        return array_values(collect($personIds)
            ->filter(fn (mixed $personId): bool => is_string($personId) && Str::isUuid($personId))
            ->unique()
            ->all());
    }

    /** @return list<array<string, mixed>> */
    public function canonicalKeyPeople(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        return array_values(collect($rows)->filter(fn (mixed $row): bool => is_array($row))->map(static fn (array $row): array => [
            'role_code' => $row['role_code'] ?? null,
            'involveable_type' => ($row['involveable_type'] ?? null) === 'person' ? 'person' : null,
            'involveable_id' => $row['involveable_id'] ?? null,
            'display_name' => $row['display_name'] ?? null,
            'visibility' => $row['visibility'] ?? 'public',
            'notes' => $row['notes'] ?? null,
        ])->all());
    }

    public function syncEventReferences(PackageEvent $event, mixed $references): void
    {
        $ids = $this->referenceIds($references);

        if ($ids !== []) {
            $this->referenceSync->handle($event, 'reference', $ids, 'book', 'public');
        }
    }

    public function syncSessionReferences(PackageEvent $event, EventOccurrence $occurrence, EventSession $session, mixed $references): void
    {
        if ((string) $session->event_id !== (string) $event->getKey() || (string) $session->event_occurrence_id !== (string) $occurrence->getKey()) {
            throw new InvalidArgumentException('The session does not belong to the submitted event occurrence.');
        }

        if (is_array($references)) {
            $this->referenceSync->handle($session, 'reference', $this->referenceIds($references), 'book', 'public');
        }
    }

    public function syncOccurrenceReferences(PackageEvent $event, EventOccurrence $occurrence, mixed $references): void
    {
        if ((string) $occurrence->event_id !== (string) $event->getKey()) {
            throw new InvalidArgumentException('The occurrence does not belong to the submitted event.');
        }

        if (is_array($references)) {
            $this->referenceSync->handle($occurrence, 'reference', $this->referenceIds($references), 'book', 'public');
        }
    }

    /** @return list<string> */
    private function referenceIds(mixed $references): array
    {
        if (! is_array($references)) {
            return [];
        }

        return array_values(array_unique(array_filter($references, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
    }
}
