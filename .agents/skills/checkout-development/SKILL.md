---
name: checkout-development
description: Develop and integrate the AIArmada Checkout package with owner-scoped sessions, immutable results, pluggable steps and attempt-fenced payment flows.
---

# Checkout development

Read the package's `CONTEXT.md`, `docs/04-usage.md`, `docs/05-checkout-steps.md` and `docs/07-payment-flow.md` before changing a flow.

## Use checkout

```php
use AIArmada\Checkout\Facades\Checkout;

// Authorize the cart for the current actor before starting checkout.
$session = Checkout::startCheckout($cartId);
$result = Checkout::processCheckout($session);

if ($result->requiresRedirect()) {
    return redirect($result->redirectUrl);
}
```

A successful result may contain an order ID; a pending or reconciling payment must not create a second charge. Use the immutable result status and metadata to distinguish outcomes. Never mutate the result DTO.

## Extend

- Implement `Runtime\CheckoutStepInterface` and register factories through `Runtime\StepContributor` tagged `checkout.steps`.
- Implement `Runtime\PaymentProcessorInterface` for a custom gateway. Keep provider-specific transport in a driver, and implement compensation only where the gateway actually supports it.
- Keep checkout session mutations in `Persistence\CheckoutSessionStore`; framework-bound steps may persist their own step data via its `setStepData` method. Do not add Eloquent to pure Contracts or Data.
- Keep browser and webhook validation in thin entry points and use the locked callback action. Preserve idempotency keys, payment-attempt revisions, exact owner identity, and complete compensation for failures.

## Verify

In the commerce monorepo, add tests under `tests/src/Checkout/` or the relevant sibling package suite at the root. Run `vendor/bin/pest --parallel tests/src/Checkout`, root PHPStan and Pint, and `vendor/bin/dune architecture`.
