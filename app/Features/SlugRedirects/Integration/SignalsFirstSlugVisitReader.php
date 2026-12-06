<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Integration;

use AIArmada\CommerceSupport\Features\SlugRedirects\Api\FirstSlugVisitReader;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;

final readonly class SignalsFirstSlugVisitReader implements FirstSlugVisitReader
{
    public function firstVisitedAt(string $path): ?CarbonImmutable
    {
        $trackedProperty = TrackedProperty::query()
            ->globalOnly()
            ->where('slug', (string) config('signals.integrations.browser.tracked_property.slug', 'ilmu360'))
            ->first();

        if (! $trackedProperty instanceof TrackedProperty) {
            return null;
        }

        /** @var CarbonImmutable|string|null $occurredAt */
        $occurredAt = SignalEvent::query()
            ->globalOnly()
            ->where('tracked_property_id', (string) $trackedProperty->getKey())
            ->where('event_name', (string) config('signals.defaults.page_view_event_name', 'page_view'))
            ->where('path', $path)
            ->orderBy('occurred_at')
            ->value('occurred_at');

        if ($occurredAt instanceof CarbonImmutable) {
            return $occurredAt;
        }

        if (is_string($occurredAt) && trim($occurredAt) !== '') {
            return CarbonImmutable::parse($occurredAt);
        }

        return null;
    }
}
