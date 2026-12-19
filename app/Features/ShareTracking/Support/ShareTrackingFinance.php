<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Support;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;

final readonly class ShareTrackingFinance
{
    /**
     * Canonical persisted settlement values only.
     *
     * StateCaster::set always persists ::getMorphClass(), so paid is the only
     * monetary settlement storage schema. A fully-qualified class name is a
     * legitimate PHP constructor input, never a second stored form, so it
     * must never appear in storage readers or whereIn aliases. Reversed
     * alone is not monetary: zero-value reversed share facts carry explicit
     * correction evidence and remain deletable nonfinancial history, while
     * payout-linked or nonzero reversal legs stay monetary via their money
     * counters.
     *
     * @return list<string>
     */
    public static function settledStatusValues(): array
    {
        return [
            PaidConversion::$name,
        ];
    }

    public static function isSettledStatus(mixed $status): bool
    {
        if ($status instanceof ConversionStatus) {
            return $status instanceof PaidConversion;
        }

        return is_string($status) && in_array($status, self::settledStatusValues(), true);
    }

    public static function isMonetaryConversion(AffiliateConversion $conversion): bool
    {
        if ($conversion->affiliate_payout_id !== null || $conversion->paid_at !== null) {
            return true;
        }

        if ((int) $conversion->commission_minor !== 0
            || (int) $conversion->held_minor !== 0
            || (int) $conversion->value_minor !== 0
            || (int) $conversion->subtotal_minor !== 0) {
            return true;
        }

        return self::isSettledStatus($conversion->status);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function isMonetaryConversionAttributes(array $attributes): bool
    {
        if (($attributes['affiliate_payout_id'] ?? null) !== null || ($attributes['paid_at'] ?? null) !== null) {
            return true;
        }

        foreach (['commission_minor', 'held_minor', 'value_minor', 'subtotal_minor'] as $field) {
            if ((int) ($attributes[$field] ?? 0) !== 0) {
                return true;
            }
        }

        return self::isSettledStatus($attributes['status'] ?? null);
    }
}
