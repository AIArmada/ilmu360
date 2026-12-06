<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Queries;

use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\ResolveSlugRedirectAction;
use App\Features\SlugRedirects\Api\SlugRedirectLookup;
use App\Features\SlugRedirects\Api\SlugRedirectMatch;
use InvalidArgumentException;

final readonly class DatabaseSlugRedirectLookup implements SlugRedirectLookup
{
    public function __construct(private ResolveSlugRedirectAction $reader) {}

    public function findBySourcePath(string $sourcePath): ?SlugRedirectMatch
    {
        try {
            $slugRedirect = $this->reader->execute($sourcePath);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (! $slugRedirect instanceof \AIArmada\CommerceSupport\Features\SlugRedirects\Models\SlugRedirect) {
            return null;
        }

        return new SlugRedirectMatch(
            (string) $slugRedirect->getKey(),
            $slugRedirect->redirectable_type,
            $slugRedirect->redirectable_id,
        );
    }
}
