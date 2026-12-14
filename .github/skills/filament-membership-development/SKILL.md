---
name: filament-membership-development
description: Integrate subject-scoped Filament membership relation managers.
---

# Filament Membership

Reusable Filament 5 relation managers for subjects using `AIArmada\Membership\Traits\HasMembers`.

Install `aiarmada/filament-membership` and extend the three abstract relation managers under `AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers`. Register the concrete managers in the host resource's `getRelations()`. Implement `authorizeSubject(Model $subject): void`, throwing an authorization exception on denial. Direct addition is disabled by default. Organizations use recipient-bound invitations and approved applications. Only a trusted host with independently established consent may enable direct addition by overriding both `allowsDirectAddition()` and `findEligibleUserByEmail()`. Return only a uniquely eligible persisted user in the current subject scope using an indexed normalized email lookup. Existing memberships are rejected under the subject lock. Mutations delegate to core membership actions. Owner assignment and transfer are excluded; use the subject's ownership workflow. No panel-wide resources are registered automatically.

Organization integration lives in `aiarmada/filament-organizations`. Tests live under the monorepo root `tests/src/FilamentMembership`.
