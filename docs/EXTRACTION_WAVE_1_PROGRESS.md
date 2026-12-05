# Membership extraction consumer checkpoint

Candidate upstream: Commerce PR 89, `bd9ce2dfc685ff7640bccd6d25c0bc63c77ec42d`.
Target: Ilmu360 refactor.

- Replaced invitation writers with package actions and configured audited invitation model.
- Registered host email channel, using encrypted queued private delivery.
- Removed duplicate submit guards, mapped typed conflicts to existing application outcomes.
- Delegated owner bootstrap and transfer; explicit permission remains host-owned.
- Removed unrestricted bulk member-detach seam; package subject deletion handles roles and pivots.
- Tightened feature manifest, updated direct integration tests.

Pending: full CI on candidate, exact caller inventory, concurrency tests, account lifecycle ownership policy review, candidate migration rebuild verification. Do not merge before green upstream and consumer checks.
