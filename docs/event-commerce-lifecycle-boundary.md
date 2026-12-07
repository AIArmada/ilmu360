# Event commerce and lifecycle boundary

## Commerce capability

The authoritative domain values are Events `RegistrationMode` and Ticketing `PricingMode`; no additional persisted mode enum is needed.

| Product scenario | Pricing | Registration | Additional policy |
| --- | --- | --- | --- |
| Free open | free | none | Walk-in eligibility; no required registration. |
| Free RSVP | free | required | Registration; ticket/pass issuance determined by event policy. |
| Free ticketed | free | required | Registration plus pass issuance. |
| Paid ticketed | paid | required | Paid checkout and order-linked fulfillment. |
| Mixed ticketed | mixed | required | Free and paid ticket types. |

Optional registration remains a distinct package registration mode. A non-free event cannot declare registration mode none. The package admission writer validates the combination, ticket prices, capacity and seating. The host's catalog is a product presentation subset, not a second domain enum. The public paid checkout flag controls availability of the public checkout entry point, not whether the paid and mixed domain modes exist. Unsupported default pricing values fail rather than silently switching to free.

## Event lifecycle comparison

Commerce `Features/Catalog/States/EventStatus/EventStatus.php` represents operational publication, scheduling and completion. Its `DefaultEventLifecycleWorkflow` records domain changes and emits domain lifecycle events. Ilmu360 `Features/Events/States/EventStatus/EventStatus.php` represents editorial publication decisions, with host moderation history, actor/reason validation, entity verification, search visibility and notification effects. They use the same configured Event model but do not represent the same machine.

| State | Commerce allowed targets | Ilmu360 allowed targets |
| --- | --- | --- |
| draft | pending_review, scheduled, archived | pending |
| pending_review | scheduled, published, cancelled, archived | — |
| pending | — | approved, needs_changes, rejected, cancelled |
| scheduled | published, delayed, postponed, cancelled, completed, archived | — |
| published | delayed, postponed, rescheduled, cancelled, completed, archived | — |
| approved | — | cancelled, pending |
| needs_changes | — | pending, draft |
| rejected | — | pending, draft |
| cancelled | rescheduled, archived | pending, draft |
| delayed | published, postponed, rescheduled, cancelled, completed | — |
| postponed | rescheduled, published, cancelled | — |
| rescheduled | published, delayed, postponed, cancelled, completed | — |
| completed | archived | — |
| expired | archived | — |
| archived, voided | — | — |

Host transition details:
- SubmitForModeration: pending, last-state timestamp and after-commit submitter/moderator notification.
- ApproveEvent: requires an occurrence; records moderator decision, publication timestamp, resolves escalations, verifies linked entities only for privileged moderators, indexes and notifies after commit.
- RequestChanges/RejectEvent: moderator and reason required, review history and escalation resolution, notifications; rejection removes search entry.
- CancelEvent: moderator required, cancellation timestamp, moderation history and participation reversal; cancelled events remain discoverable, notification after commit.
- RemoderateEvent/ReconsiderEvent: pending, review history; re-moderation removes search entry and notifies moderators. Reconsideration retains its distinct notification behavior.
- RevertToDraft: clears publication timestamp and removes search entry after commit.

The package publication transition does not imply host verification authority, editorial approval or reconsideration; equating the backing strings would weaken moderation or invent operational transitions. Keep the host workflow distinct. Do not route the host Event cast through Commerce operational state classes. Shared occurrence/session states, registration and ticketing policies remain canonical. Any future unification requires separating persisted editorial and operational status with an explicit domain design, not aliasing state names or introducing fallback transitions.

Source comparison: Commerce `04c68e94723e2bdaa582d12bc3e9404455ba8167`, Ilmu360 `fd396eaceef2b8a7ef339c7ac052671bba6d7937`. This is source-level evidence, not runtime certification; verify all transition/rollback cases at final paired heads.
