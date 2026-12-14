---
name: cashier-development
description: Develop integrations with cashier using its Dune package boundaries.
---

# cashier development

Cashier is the unified billing abstraction for Stripe and CHIP. Resolve gateways through the Cashier facade and GatewayContract; concrete SDK adapters live under Drivers. Use Actions for billing operations, Queries for subscription reads, and EntryPoints for CLI commands. Scope billable records to the current owner before payment or subscription changes; owner mode is enabled by `commerce-support.owner.enabled` or the billable model's own owner scope, and disabled tenancy stays single-tenant functional. Never trust unsigned HTTP webhook payloads; pass the raw request body to `SyncWebhook`, and replay only gateway-fetched events by ID through `ReplayWebhook`.

Use InvoiceContract::customerId() to compare customer identity; findInvoice() enforces both the requested billable and owner scope. Refunds must authorize the payment before any provider mutation.

Read the package documentation and tests for current APIs. Verify changed behavior using the monorepo Pest suite and the package architecture checks.
