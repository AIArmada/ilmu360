---
paths:
  - app/Platform/**
---

# Platform Core

Keep shared infrastructure and native Laravel composition separate from product-specific behavior. Platform service providers compose existing feature providers and extension registrations explicitly. Preserve provider registration order, native route caching, production destructive-command protection, and application lifecycle behavior.

Feature manifests and Dune configuration are development-only; never read them at runtime. Follow the package-managed `dune-development` skill and verify native cache and route parity on composition changes.
