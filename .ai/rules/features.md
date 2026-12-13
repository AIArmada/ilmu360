---
paths:
  - app/Features/**
---

# Feature Modules

Follow the package-managed `dune-development` skill and its references.

- Declare logical ownership as a unique list in `feature.json`; use `Api/` or exact feature-relative exports for intentional public contracts.
- Use native Laravel providers, models, relationships, transactions and lifecycle behavior. Do not add writer lists or restructure valid Laravel code to satisfy unresolved static evidence.
- Keep authorization, tenant scoping, rollback, and retry behavior correct across entry points. Add regression tests for confirmed violations.
- Register runtime providers and extension contributions explicitly through native Laravel composition; manifests are development-only.
