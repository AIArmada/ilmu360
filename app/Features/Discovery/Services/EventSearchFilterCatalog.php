<?php

declare(strict_types=1);

namespace App\Features\Discovery\Services;

use App\Features\Discovery\Api\SearchFilterCatalog;
use App\Features\Events\Api\EventFormatPresenter;
use App\Features\Events\Api\Enums\EventAgeGroup;
use AIArmada\Events\Data\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Api\EventCategoryCatalog;
use App\Features\Prayer\Api\EventPrayerTime;

final readonly class EventSearchFilterCatalog implements SearchFilterCatalog
{
    public function __construct(private EventCategoryCatalog $categories) {}

    public function allowedValues(string $filterKey): array
    {
        return match ($filterKey) {
            'event_format' => array_column(EventFormat::cases(), 'value'),
            'gender' => array_column(EventGenderRestriction::cases(), 'value'),
            'age_group' => array_column(EventAgeGroup::cases(), 'value'),
            'key_person_roles' => array_keys(EventKeyPersonRole::nonSpeakerOptions()),
            'prayer_time' => array_column(EventPrayerTime::cases(), 'value'),
            'timing_mode' => array_column(TimingMode::cases(), 'value'),
            'time_scope' => ['upcoming', 'past', 'all'],
            default => [],
        };
    }

    public function label(string $filterKey, string $value): ?string
    {
        $label = match ($filterKey) {
            'event_format' => EventFormatPresenter::label(EventFormat::tryFrom($value)),
            'gender' => EventGenderRestriction::tryFrom($value)?->getLabel(),
            'age_group' => EventAgeGroup::tryFrom($value)?->getLabel(),
            'key_person_roles' => EventKeyPersonRole::tryFrom($value)?->getLabel(),
            'prayer_time' => EventPrayerTime::tryFrom($value)?->getLabel(),
            'timing_mode' => TimingMode::tryFrom($value)?->label(),
            'event_category_ids' => $this->categories->options()[$value] ?? null,
            'time_scope' => match ($value) {
                'upcoming' => __('Upcoming'),
                'past' => __('Past'),
                'all' => __('All Time'),
                default => null,
            },
            default => null,
        };

        return is_string($label) ? $label : null;
    }

    public function validCategoryIds(array $ids): array
    {
        return $this->categories->validTermIds($ids);
    }
}
