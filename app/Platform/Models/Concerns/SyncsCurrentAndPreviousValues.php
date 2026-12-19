<?php

namespace App\Platform\Models\Concerns;

trait SyncsCurrentAndPreviousValues
{
    use NormalizesComparableStrings;

    /**
     * @param  callable(string): mixed  ...$syncers
     */
    protected function syncCurrentAndPreviousString(mixed $currentValue, mixed $previousValue, callable ...$syncers): void
    {
        $normalizedCurrentValue = $this->normalizeComparableString($currentValue);

        if ($normalizedCurrentValue === null) {
            return;
        }

        foreach ($syncers as $syncer) {
            $syncer($normalizedCurrentValue);
        }

        $normalizedPreviousValue = $this->normalizeComparableString($previousValue);

        if ($normalizedPreviousValue === null || $normalizedPreviousValue === $normalizedCurrentValue) {
            return;
        }

        foreach ($syncers as $syncer) {
            $syncer($normalizedPreviousValue);
        }
    }
}
