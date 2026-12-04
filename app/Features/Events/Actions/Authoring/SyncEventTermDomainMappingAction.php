<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Api\EventTaxonomyCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class SyncEventTermDomainMappingAction
{
    public function handle(EventTerm $record, mixed $state): void
    {
        $state ??= [];

        if (! is_array($state) || ! array_is_list($state)) {
            throw ValidationException::withMessages(['domain_ids' => __('Select valid domains.')]);
        }

        foreach ($state as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw ValidationException::withMessages(['domain_ids' => __('Select valid domains.')]);
            }
        }

        $ids = array_values(array_unique($state));

        $record->getConnection()->transaction(function () use ($record, $ids): void {
            $current = EventTerm::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();

            if ($ids !== []) {
                $taxonomyCode = $current->taxonomy()->value('code');

                if (! in_array($taxonomyCode, [EventTaxonomyCode::Discipline->value, EventTaxonomyCode::Issue->value], true)
                    || EventTerm::query()
                        ->whereKey($ids)
                        ->where('is_active', true)
                        ->whereHas('taxonomy', fn (Builder $query): Builder => $query->where('code', EventTaxonomyCode::Domain->value))
                        ->count() !== count($ids)) {
                    throw ValidationException::withMessages(['domain_ids' => __('Select valid domains.')]);
                }
            }

            $metadata = $current->metadata ?? [];

            if ($ids === []) {
                unset($metadata['domain_ids']);
            } else {
                $metadata['domain_ids'] = $ids;
            }

            $current->metadata = $metadata === [] ? null : $metadata;

            if (! $current->save()) {
                throw new RuntimeException('Event term update was vetoed.');
            }

            $record->setRawAttributes($current->getAttributes(), true);
        });
    }
}
