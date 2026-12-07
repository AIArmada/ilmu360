<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Taxonomy\Actions\ManageEventTermAction;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Api\EventTaxonomyCode;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class SyncEventTermDomainMappingAction
{
    public function __construct(private ManageEventTermAction $terms) {}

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

        try {
            $this->terms->replaceMetadataTermIds(
                $record,
                'domain_ids',
                $ids,
                [EventTaxonomyCode::Discipline->value, EventTaxonomyCode::Issue->value],
                EventTaxonomyCode::Domain->value,
            );
        } catch (ValidationException) {
            throw ValidationException::withMessages(['domain_ids' => __('Select valid domains.')]);
        }
    }
}
