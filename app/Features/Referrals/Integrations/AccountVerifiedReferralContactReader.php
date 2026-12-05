<?php

declare(strict_types=1);

namespace App\Features\Referrals\Integrations;

use AIArmada\Referrals\Contracts\VerifiedReferralContactReader;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Support\Str;

final readonly class AccountVerifiedReferralContactReader implements VerifiedReferralContactReader
{
    /** @return list<string> */
    public function contacts(string $actorType, string $actorId): array
    {
        $class = MorphModelResolver::resolve('user');

        if (! Str::isUuid($actorId) || (new $class)->getMorphClass() !== $actorType) {
            return [];
        }

        $actor = $class::query()->whereKey($actorId)->firstOrFail();
        $contacts = [];

        foreach (['email', 'phone'] as $field) {
            $contact = $actor->getAttribute($field);

            if ($actor->getAttribute($field.'_verified_at') !== null && is_string($contact) && trim($contact) !== '') {
                $contacts[] = trim($contact);
            }
        }

        return $contacts;
    }
}
