<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Sales App v1.1 permissions for every "Sales Representative#{business}" role
 * (same role matching as the earlier sales-rep permission migrations):
 *  - so.view_own / so.create / so.update_own / so.delete_own : orders + edit after submit
 *  - access_own_sell_return : customer returns from the app (stock added back)
 *
 * Price override (edit_product_price_from_sales_app) is NOT granted here — give it per role if wanted.
 */
return new class extends Migration
{
    private array $grant = [
        'so.view_own',
        'so.create',
        'so.update_own',
        'so.delete_own',
        'access_own_sell_return',
    ];

    public function up(): void
    {
        foreach ($this->grant as $name) {
            Permission::findOrCreate($name, 'web');
        }
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        foreach ($this->salesRoles() as $role) {
            foreach ($this->grant as $permission) {
                if (! $role->hasPermissionTo($permission)) {
                    $role->givePermissionTo($permission);
                }
            }
        }

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Only remove what this migration introduced (keep pre-existing so.* grants).
        foreach ($this->salesRoles() as $role) {
            foreach (['access_own_sell_return'] as $permission) {
                if ($role->hasPermissionTo($permission)) {
                    $role->revokePermissionTo($permission);
                }
            }
        }
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
    }

    private function salesRoles()
    {
        return Role::query()
            ->where('guard_name', 'web')
            ->where(function ($q) {
                $q->where('name', 'like', 'Sales Representative#%')
                    ->orWhere('name', 'like', 'Sales#%');
            })
            ->get()
            ->filter(function ($role) {
                $name = (string) $role->name;

                return stripos($name, 'Sales Representative#') === 0 || preg_match('/^Sales#\d+$/', $name);
            });
    }
};
