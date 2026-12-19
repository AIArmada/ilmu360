<?php

declare(strict_types=1);

namespace App\Features\Rewards\Support;

use Illuminate\Support\Str;

final class RewardPayoutMethods
{
    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $methods = config('rewards.payouts.methods', []);
        $methods = is_array($methods) ? $methods : [];

        $options = [];

        foreach ($methods as $method) {
            if (! is_string($method) || $method === '') {
                continue;
            }

            $options[$method] = Str::ucfirst(str_replace('_', ' ', $method));
        }

        return $options;
    }
}
