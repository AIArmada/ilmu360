<?php

declare(strict_types=1);

namespace Database\Seeders;

use AIArmada\Affiliates\Authorization\AffiliatePermission;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        // Spatie resolves findOrCreate() from the cached permission collection
        // (Redis), which survives `migrate:fresh`. Without flushing first, a
        // stale cache makes every lookup hit and skips the DB inserts, so the
        // later givePermissionTo() fails on an empty table.
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = [
            'feedback.blocked',
            'institution.view',
            'institution.update',
            'institution.delete',
            'institution.manageMembers',
            'institution.manageDonationChannels',
            'person.viewAny',
            'person.view',
            'person.create',
            'person.update',
            'person.delete',
            'person.manageMembers',
            'event.view',
            'event.create',
            'event.update',
            'event.delete',
            'event.manageMembers',
            'event.viewRegistrations',
            'event.manageAttendance',
            'event.manageAdmissions',
            'event.exportRegistrations',
            'affiliate.viewAny',
            'affiliate.view',
            'affiliate.update',
            'affiliate.approve',
            AffiliatePermission::ManageCommission->value,
            AffiliatePermission::ViewAnalytics->value,
            AffiliatePermission::ReviewEvidence->value,
            'affiliate-conversion.viewAny',
            'affiliate-conversion.view',
            'affiliate-conversion.update',
            'affiliate-fraud-signal.viewAny',
            'affiliate-fraud-signal.view',
            'affiliate-fraud-signal.update',
            'affiliate-payout.viewAny',
            'affiliate-payout.view',
            'affiliate-payout.update',
            'affiliate-program.viewAny',
            'affiliate-program-creative.viewAny',
            'affiliate-commission-template.viewAny',
            'affiliate-link.viewAny',
            'affiliate-link.update',
            'affiliate-touchpoint.viewAny',
            'affiliate-customer-assignment.viewAny',
            'affiliate-support-ticket.viewAny',
            'affiliate-tax-document.viewAny',
        ];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        // findOrCreate populates Spatie's in-memory permission collection on
        // first read and never refreshes it, so newly created rows are
        // invisible to givePermissionTo() in the same process (notably on a
        // fresh database). Bust the cache before assigning.
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::findOrCreate('admin', 'web')->givePermissionTo([
            'person.viewAny',
            'person.view',
            'person.create',
            'person.update',
            'person.delete',
            'person.manageMembers',
            'affiliate.viewAny',
            'affiliate.view',
            'affiliate.update',
            'affiliate.approve',
            AffiliatePermission::ManageCommission->value,
            AffiliatePermission::ViewAnalytics->value,
            AffiliatePermission::ReviewEvidence->value,
            'affiliate-conversion.viewAny',
            'affiliate-conversion.view',
            'affiliate-conversion.update',
            'affiliate-fraud-signal.viewAny',
            'affiliate-fraud-signal.view',
            'affiliate-fraud-signal.update',
            'affiliate-payout.viewAny',
            'affiliate-payout.view',
            'affiliate-payout.update',
            'affiliate-program.viewAny',
            'affiliate-program-creative.viewAny',
            'affiliate-commission-template.viewAny',
            'affiliate-link.viewAny',
            'affiliate-link.update',
            'affiliate-touchpoint.viewAny',
            'affiliate-customer-assignment.viewAny',
            'affiliate-support-ticket.viewAny',
            'affiliate-tax-document.viewAny',
        ]);
    }
}
