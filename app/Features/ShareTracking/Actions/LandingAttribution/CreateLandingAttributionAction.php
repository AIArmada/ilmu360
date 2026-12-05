<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\LandingAttribution;

use AIArmada\Affiliates\Features\Attribution\Actions\CreateLandingAttribution;
use App\Features\ShareTracking\Api\CreateLandingAttributionData;
use App\Features\ShareTracking\Api\LandingAttributionReceipt;
use App\Features\ShareTracking\Api\LandingAttributionWriter;

/**
 * Creates package-owned landing attribution rows without exposing the model.
 * The caller owns the surrounding transaction and browser-selection ordering.
 */
final readonly class CreateLandingAttributionAction implements LandingAttributionWriter
{
    public function __construct(private CreateLandingAttribution $writer) {}

    public function createLandingAttribution(CreateLandingAttributionData $data): LandingAttributionReceipt
    {
        $attribution = $this->writer->handle($data->toPackageData(), (int) config('share-tracking.ttl_days', 30));
        $acceptedAt = $attribution->first_seen_at?->toImmutable() ?? throw new \RuntimeException('Landing attribution has no acceptance timestamp.');

        return new LandingAttributionReceipt(
            attributionId: (string) $attribution->getKey(),
            cookieValue: (string) $attribution->cookie_value,
            affiliateId: (string) $attribution->affiliate_id,
            affiliateCode: (string) $attribution->affiliate_code,
            source: $attribution->source,
            medium: $attribution->medium,
            campaign: $attribution->campaign,
            term: $attribution->term,
            content: $attribution->content,
            subjectTitleSnapshot: $attribution->subject_title_snapshot,
            affiliateLinkId: $attribution->affiliate_link_id,
            visitorKey: $attribution->visitor_key,
            channel: $attribution->channel,
            origin: $attribution->origin,
            acceptedAt: $acceptedAt,
        );
    }

}
