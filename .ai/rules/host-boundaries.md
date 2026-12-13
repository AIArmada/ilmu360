---
paths:
  - app/Host/**
---

# Host & External Boundaries

Follow the package-managed `dune-development` skill. Keep existing integration boundaries where they serve application behavior and testing; native Laravel services and external I/O may live in the appropriate owning feature. Do not require a Host adapter or pure interface merely because a dependency uses Laravel or a third-party SDK.

Validate external payloads and preserve authorization, transaction boundaries and failure behavior. Do not move implementation across ownership boundaries merely to avoid a diagnostic.
