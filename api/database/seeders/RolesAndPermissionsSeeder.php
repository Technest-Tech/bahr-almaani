<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * Permission catalog. Grouped by module (see docs/03-modules-and-api.md).
     */
    private const PERMISSIONS = [
        // M2 — users & roles
        'users.view',
        'users.manage',
        'roles.manage',
        // M3 — clients & projects
        'clients.view',
        'clients.manage',
        'projects.view',
        'projects.manage',   // create / edit / publish / cancel / withdraw
        'projects.review',   // open review / request revision / approve
        'projects.view-all', // every PM's projects, not only one's own (2026-09-19)
        // M4 — translator portal
        'portal.access',
        // M6/M7 — dashboard & reports
        'dashboard.view',
        'reports.view',
        'reports.export',
        // M8 — audit
        'activity-log.view',
        // M9 — letterheads
        'letterheads.view',
        'letterheads.manage',
        // M10/M12 — settings
        'settings.manage',
        // M13 — public-site quote requests
        'quotes.view',
        'quotes.manage',     // price it, send the quote, triage, delete
        'quotes.convert',    // turn an accepted request into a project
        // Invoices — client billing (change request agreed 2026-09-05)
        'invoices.view',
        'invoices.manage',   // issue an invoice
        // Team feedback — bug reports and suggestions from the floating button.
        // Sending one needs no permission; this is seeing everyone's and triaging.
        'feedback.manage',
    ];

    private const ROLES = [
        'admin' => '*',
        'project_manager' => [
            'clients.view', 'clients.manage',
            'projects.view', 'projects.manage', 'projects.review',
            'dashboard.view', 'reports.view', 'reports.export',
            'letterheads.view',
            'quotes.view', 'quotes.manage', 'quotes.convert',
            'invoices.view', 'invoices.manage',
        ],
        'translator' => [
            'portal.access',
        ],
        // Pricing an enquiry is accounting work, so the accountant answers clients
        // directly. Converting one into a project is not — that schedules translators,
        // so it stays with the PM.
        // Billing covers every PM's finished work, hence projects.view-all — it
        // widens what the invoice dialog lists; it opens no project pages.
        'accountant' => [
            'dashboard.view', 'reports.view', 'reports.export',
            'quotes.view', 'quotes.manage',
            'invoices.view', 'invoices.manage',
            'projects.view-all',
        ],
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        foreach (self::ROLES as $role => $permissions) {
            $role = Role::findOrCreate($role, 'web');
            $role->syncPermissions($permissions === '*' ? self::PERMISSIONS : $permissions);
        }
    }
}
