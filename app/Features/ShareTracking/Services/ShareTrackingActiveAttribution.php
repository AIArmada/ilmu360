<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Services;

use App\Features\ShareTracking\Api\ActiveAttribution;
use Illuminate\Http\Request;

final readonly class ShareTrackingActiveAttribution implements ActiveAttribution
{
    public function __construct(private AffiliatesShareTrackingService $shareTracking) {}

    public function resolveId(?object $request = null): ?string
    {
        $httpRequest = $request instanceof Request ? $request : null;

        return $this->shareTracking->resolveActiveAttribution($httpRequest instanceof Request ? \App\Shared\ShareTracking\ShareRequestContext::fromRequest($httpRequest) : null)?->id;
    }
}
