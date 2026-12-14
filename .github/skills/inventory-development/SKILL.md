---
name: inventory-development
description: Implement stock movements and scoped capacity using Inventory domain boundaries.
---

# Inventory

Use named stock actions for receiving, shipping, transfer and adjustment. Use `UpdateInventoryLevel` for operator edits and `DeleteInventoryLevel` for deletion. Persisted balance writes and deletes require the owning transactional persistence path; never mutate stock balances through direct Eloquent model saves. Use the checkout reservation contract with immutable request/result DTOs. Use `ScopedCapacityReservationServiceInterface` for non-warehouse capacity and never access feature-private capacity models. Resolve explicit owner context before mutations. Verify stock and reservation invariants with Pest and package architecture checks.

Serial lifecycle mutations belong to `AIArmada\Inventory\Features\Traceability\Persistence\SerialService`. Use `AIArmada\Inventory\Features\Traceability\Queries\SerialLookupService` for `findBySerialNumber`, `getForModel`, `getAvailableForSale`, and `getHistory`; do not query through the mutation service.

Use `AIArmada\Inventory\Features\Traceability\Queries\BatchLookupService` for batch lookup, allocatable batches and total available quantities; use `ExpiryMonitorService` for expiry queries and `Actions\ProcessExpiredBatches` for expiration mutations. `BatchService` owns batch lifecycle writes.

A located serial must match its batch's inventory identity and location. Batch transfers cannot strand located serials, and serial transfers and returns must retain the batch location. Do not implicitly reassign serials or discard traceability links.

Composite cart and order stock demand belongs to `AIArmada\Inventory\Queries\InventoryDemandResolver`. The Reservations query resolves frozen component snapshots and aggregates demand by actual inventory identity before allocating or deducting stock.

Use the pure `AIArmada\Inventory\Data\AllocationStrategy` enum when selecting allocation strategies across the stock and reservation boundaries.

Read per-location sellable quantity through the canonical `InventoryLevel::$available` attribute. Aggregate availability by clamping each location's on-hand minus reserved quantity to zero before summing.

The Backorders feature owns its model states (`AIArmada\Inventory\Features\Backorders\States`). Register the stock health entry point `AIArmada\Inventory\Features\Stock\EntryPoints\Health\LowStockCheck` for active-location sellable stock checks.

Use `CartStockValidation` and `CartStockAllocation` from the Reservations API to validate and reserve the explicit checkout cart without accessing the ambient cart manager. Use `CartStockReservations` to commit or release ordinary cart allocations by their persisted reference.
