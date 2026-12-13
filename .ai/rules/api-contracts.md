---
paths:
  - app/Features/*/Api/**
  - app/Shared/Contracts/**
---

# Public API & Shared Contracts

Follow the package-managed `dune-development` skill for the canonical public API and ownership rules. Export exact intentionally shared classes; preserve native Laravel contracts, model relationships, builders, requests and responses when they are appropriate. Do not introduce DTOs, wrappers or indirection solely to satisfy static analysis.

Validate and parse untrusted payloads at the appropriate transport boundary. Preserve existing domain invariants, authorization and observable behavior. Public access to an exported class does not transfer write ownership.
