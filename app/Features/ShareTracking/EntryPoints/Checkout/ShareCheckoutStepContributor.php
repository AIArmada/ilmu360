<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\EntryPoints\Checkout;

use AIArmada\Checkout\Runtime\CheckoutStepInterface;
use AIArmada\Checkout\Runtime\StepContributor;
use Closure;

final readonly class ShareCheckoutStepContributor implements StepContributor
{
    /** @return array<string, Closure(): CheckoutStepInterface> */
    public function steps(): array
    {
        return [
            'record_checkout_share_provenance' => fn (): CheckoutStepInterface => app(RecordCheckoutShareProvenanceStep::class),
        ];
    }
}
