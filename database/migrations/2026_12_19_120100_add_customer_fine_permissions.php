<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        foreach (['view', 'impose', 'edit', 'cancel', 'exempt', 'collect', 'rules', 'audit'] as $permission) {
            DB::table('permissions')->insertOrIgnore(['name' => 'customer-fines.'.$permission,
                'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Preserve assigned permissions and audit history across application rollbacks.
    }
};
