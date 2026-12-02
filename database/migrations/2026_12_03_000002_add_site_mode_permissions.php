<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = [
            'site-modes.view' => 'View active site mode, policies, and access logs',
            'site-modes.manage' => 'Configure non-production guardrails and site mode settings',
            'site-modes.switch' => 'Switch active site mode (Production, Demo, Beta, Testing)',
            'site-modes.policies.create' => 'Create site mode access policies',
            'site-modes.policies.update' => 'Update site mode access policies',
            'site-modes.policies.delete' => 'Soft-delete or purge site mode policies',
            'site-modes.policies.restore' => 'Restore soft-deleted site mode policies',
            'site-modes.rules.manage' => 'Manage site mode IP, email, domain, and invite rules',
            'site-modes.tokens.generate' => 'Generate or rotate site mode bypass tokens',
            'site-modes.logs.view' => 'View site mode access and write-block logs',
            'site-modes.bypass' => 'Bypass site mode restrictions automatically',
        ];

        $created = [];
        foreach ($permissions as $name => $description) {
            $created[] = Permission::firstOrCreate(
                ['name' => $name, 'guard_name' => 'web'],
                ['module' => 'Site Modes', 'description' => $description]
            );
        }

        foreach (['Super Administrator', 'Administrator'] as $roleName) {
            $roles = Role::where('name', $roleName)->where('guard_name', 'web')->get();
            foreach ($roles as $role) {
                $role->givePermissionTo($created);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::where('module', 'Site Modes')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
