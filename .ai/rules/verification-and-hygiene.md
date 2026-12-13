---
paths:
  - app/**
  - tests/**
  - verify/**
---

# Verification and Hygiene

Follow the package-managed `dune-development` skill, including its no-comments policy and canonical completion gate. Never introduce compatibility shims, legacy wrappers, backfills, suppressions or duplicate execution paths.

Run `vendor/bin/dune sync`, `vendor/bin/dune doctor` and `vendor/bin/dune ci`. Verify native route and cache parity for structural changes and clean no-dev runtime behavior. Run consumer-owned Pint and Rector directly.

Test observable behavior: HTTP contracts, persisted database state, tenant and actor authorization, rollback, idempotency and failure handling. Unknown ownership evidence needs focused behavioral proof, not speculative rewrites of Laravel.
