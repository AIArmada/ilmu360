<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Taxonomy\Actions\EnsureEventTaxonomyTermAction as EnsurePackageEventTaxonomyTerm;
use App\Features\Events\Api\EventTaxonomyCode;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class EnsureEventTaxonomyTermAction
{
    public function __construct(private EnsurePackageEventTaxonomyTerm $terms) {}

    public function handle(string $eventTaxonomyCode, string $name): string
    {
        $name = trim($name);

        if ($name === '' || Str::slug($name) === '') {
            return '';
        }

        $type = EventTaxonomyCode::tryFrom($eventTaxonomyCode);

        if (! $type instanceof EventTaxonomyCode) {
            throw new InvalidArgumentException("Unsupported event taxonomy code [{$eventTaxonomyCode}].");
        }

        return $this->terms->handle($type->value, $name, [
            'name' => $type->label(),
            'description' => $type->description(),
            'is_hierarchical' => false,
            'is_active' => true,
        ]);
    }
}
