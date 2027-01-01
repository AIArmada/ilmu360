<?php

declare(strict_types=1);

namespace App\Features\Membership\Services;

use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MembershipSubject;
use App\Features\Membership\Api\MembershipSubjectCatalog;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Organizations\Api\OrganizationAccess;
use App\Features\Organizations\Api\OrganizationSummary;
use App\Features\Persons\Api\PersonLookup;
use App\Features\References\Api\ReferenceLookup;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final readonly class EloquentMembershipSubjectCatalog implements MembershipSubjectCatalog
{
    public function __construct(
        private MembershipDirectory $memberships,
        private InstitutionLookup $institutions,
        private PersonLookup $persons,
        private ReferenceLookup $references,
        private OrganizationAccess $organizations,
    ) {}

    public function forAccount(
        string $accountId,
        MemberSubjectType $subjectType,
        int $limit = 50,
    ): array {
        $subjectIds = array_slice(
            $this->memberships->subjectIdsFor($accountId, $subjectType),
            0,
            max(0, $limit),
        );

        $subjects = [];

        foreach ($subjectIds as $subjectId) {
            $subject = $this->find($subjectType, $subjectId);

            if ($subject instanceof MembershipSubject) {
                $subjects[] = $subject;
            }
        }

        return $subjects;
    }

    public function find(MemberSubjectType $subjectType, string $subjectId): ?MembershipSubject
    {
        if (! Str::isUuid($subjectId)) {
            return null;
        }

        return match ($subjectType) {
            MemberSubjectType::Institution => $this->fromSummary($subjectType, $this->institutions->find($subjectId)),
            MemberSubjectType::Person => $this->fromSummary($subjectType, $this->persons->find($subjectId)),
            MemberSubjectType::Reference => $this->fromSummary($subjectType, $this->references->find($subjectId)),
            MemberSubjectType::Organization => $this->fromOrganization($subjectId),
            MemberSubjectType::Event => $this->fromEvent($subjectId),
        };
    }

    /**
     * @return list<MembershipSubject>
     */
    public function allForAccount(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        $subjects = [];

        foreach ([
            MemberSubjectType::Institution,
            MemberSubjectType::Person,
            MemberSubjectType::Reference,
            MemberSubjectType::Event,
            MemberSubjectType::Organization,
        ] as $subjectType) {
            $ids = array_values(array_unique(array_filter(
                $this->memberships->subjectIdsFor($accountId, $subjectType),
                Str::isUuid(...),
            )));

            if ($ids === []) {
                continue;
            }

            foreach ($this->batchSubjects($accountId, $subjectType, $ids) as $subject) {
                $subjects[] = $subject;
            }
        }

        return $subjects;
    }

    /**
     * @param  list<string>  $ids
     * @return list<MembershipSubject>
     */
    private function batchSubjects(string $accountId, MemberSubjectType $subjectType, array $ids): array
    {
        $subjects = [];

        if ($subjectType === MemberSubjectType::Institution) {
            $summaries = $this->institutions->summariesByIds($ids);

            foreach ($ids as $id) {
                $subject = $this->fromSummary($subjectType, $summaries[$id] ?? null);

                if ($subject instanceof MembershipSubject) {
                    $subjects[] = $subject;
                }
            }

            return $subjects;
        }

        if ($subjectType === MemberSubjectType::Person) {
            $summaries = $this->persons->summariesByIds($ids);

            foreach ($ids as $id) {
                $subject = $this->fromSummary($subjectType, $summaries[$id] ?? null);

                if ($subject instanceof MembershipSubject) {
                    $subjects[] = $subject;
                }
            }

            return $subjects;
        }

        if ($subjectType === MemberSubjectType::Reference) {
            $summaries = [];

            foreach (array_chunk($ids, 500) as $batch) {
                foreach ($this->references->referencesByIds($batch) as $summary) {
                    $summaries[$summary->id] = $summary;
                }
            }

            foreach ($ids as $id) {
                $subject = $this->fromSummary($subjectType, $summaries[$id] ?? null);

                if ($subject instanceof MembershipSubject) {
                    $subjects[] = $subject;
                }
            }

            return $subjects;
        }

        if ($subjectType === MemberSubjectType::Organization) {
            foreach ($this->organizations->accessibleFor($accountId) as $summary) {
                if (in_array($summary->id, $ids, true)) {
                    $subjects[] = $this->fromOrganizationSummary($summary);
                }
            }

            return $subjects;
        }

        $modelClass = MorphModelResolver::resolve('event');
        $query = $modelClass::query()
            ->whereKey($ids)
            ->withoutGlobalScope('urus_member_visibility')
            ->withoutGlobalScope('urus_reviewer_visibility');

        if (method_exists($query, 'withoutOwnerScope')) {
            $query->withoutOwnerScope();
        }

        $events = $query->get()->keyBy(static fn (Model $model): string => (string) $model->getKey());

        foreach ($ids as $id) {
            $event = $events->get($id);

            if ($event instanceof Model) {
                $subjects[] = $this->eventSubject($event);
            }
        }

        return $subjects;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, MembershipSubject>
     */
    public function applicationSubjects(MemberSubjectType $subjectType, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, Str::isUuid(...))));
        $subjects = [];

        foreach (array_chunk($ids, 500) as $batch) {
            $summaries = match ($subjectType) {
                MemberSubjectType::Institution => $this->institutions->summariesByIds($batch),
                MemberSubjectType::Person => $this->persons->summariesByIds($batch),
                default => [],
            };

            foreach ($summaries as $id => $summary) {
                $subject = $this->fromSummary($subjectType, $summary);

                if ($subject instanceof MembershipSubject) {
                    $subjects[$id] = $subject;
                }
            }
        }

        return $subjects;
    }

    public function exists(MemberSubjectType $subjectType, string $subjectId): bool
    {
        return $this->find($subjectType, $subjectId) instanceof MembershipSubject;
    }

    public function resolveIdentifier(MemberSubjectType $subjectType, string $identifier): ?string
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        return match ($subjectType) {
            MemberSubjectType::Institution => $this->institutions->resolveIdentifier($identifier),
            MemberSubjectType::Person => $this->persons->resolveIdentifier($identifier),
            MemberSubjectType::Reference => $this->references->resolveIdentifier($identifier),
            MemberSubjectType::Organization => $this->organizations->find($identifier)?->id,
            MemberSubjectType::Event => $this->fromEvent($identifier)?->id,
        };
    }

    /**
     * @param  \App\Features\Institutions\Api\InstitutionSummary|\App\Features\Persons\Api\PersonSummary|\App\Features\References\Api\ReferenceSummary|null  $detail
     */
    private function fromSummary(MemberSubjectType $subjectType, mixed $detail): ?MembershipSubject
    {
        if ($detail === null) {
            return null;
        }

        return new MembershipSubject(
            type: $subjectType,
            id: $detail->id,
            label: $detail->title,
            publicUrl: $detail->publicUrl,
            status: $detail->status,
            imageUrl: $detail->imageUrl,
            adminUrl: $detail->adminUrl,
        );
    }

    private function fromOrganization(string $subjectId): ?MembershipSubject
    {
        $summary = $this->organizations->find($subjectId);

        if (! $summary instanceof OrganizationSummary) {
            return null;
        }

        return $this->fromOrganizationSummary($summary);
    }

    private function fromOrganizationSummary(OrganizationSummary $summary): MembershipSubject
    {
        return new MembershipSubject(
            type: MemberSubjectType::Organization,
            id: $summary->id,
            label: $summary->name,
            publicUrl: app(\App\Platform\Admin\UrusUrl::class)->routeFor(
                MemberSubjectType::Organization,
                $summary->id,
                'organization/'.$summary->id,
            ),
            status: $summary->status,
        );
    }

    private function fromEvent(string $subjectId): ?MembershipSubject
    {
        if (! Str::isUuid($subjectId)) {
            return null;
        }

        $modelClass = MorphModelResolver::resolve('event');
        $event = $modelClass::query()
            ->withoutGlobalScope('urus_member_visibility')
            ->whereKey($subjectId)
            ->first();

        if (! $event instanceof Model) {
            return null;
        }

        return $this->eventSubject($event);
    }

    private function eventSubject(Model $event): MembershipSubject
    {
        $slug = $event->getAttribute('slug');

        return new MembershipSubject(
            type: MemberSubjectType::Event,
            id: (string) $event->getKey(),
            label: (string) ($event->getAttribute('title') ?? $event->getAttribute('name') ?? ''),
            publicUrl: is_string($slug) && $slug !== ''
                ? route('events.show', ['event' => $slug])
                : null,
            status: $this->scalarValue($event->getAttribute('status')),
        );
    }

    private function scalarValue(mixed $value): ?string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
