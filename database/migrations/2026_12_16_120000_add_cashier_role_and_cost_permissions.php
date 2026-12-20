<?php

use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * The Cashier and Store Keeper roles, and the permissions to see costs, count
 * the drawer and pay companies. A role cannot be given to anyone until it has
 * a row, so an installation already running gets them here. The seeder is
 * safe to run again and touches no one's role.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new RolePermissionSeeder)->run();
    }

    public function down(): void
    {
        // Left in place: someone may hold the role.
    }
};
