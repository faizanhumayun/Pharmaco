<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Whose money paid a supplier's bill.
 *
 * `paid` is cash out of the shop's drawer. `owner_paid` is the owner's own
 * money: it never touches the drawer and is the owner's investment.
 * `is_opening` marks goods the business already had when it started here.
 * Every bill so far was paid from the drawer, which is what the defaults say.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_lines', function (Blueprint $table) {
            $table->decimal('owner_paid', 18, 2)->default(0)->after('paid');
            $table->boolean('is_opening')->default(false)->after('owner_paid');
        });

        // A closed day keeps what it was closed with, these two included.
        Schema::table('daily_closings', function (Blueprint $table) {
            $table->decimal('purchases_by_owner', 18, 2)->default(0)->after('purchases_on_account');
            $table->decimal('opening_stock_added', 18, 2)->default(0)->after('purchases_by_owner');
        });

        DB::statement('ALTER TABLE purchase_lines ADD CONSTRAINT chk_purchase_lines_owner_paid CHECK (owner_paid >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE purchase_lines DROP CONSTRAINT chk_purchase_lines_owner_paid');

        Schema::table('purchase_lines', fn (Blueprint $table) => $table->dropColumn(['owner_paid', 'is_opening']));
        Schema::table('daily_closings', fn (Blueprint $table) => $table->dropColumn(['purchases_by_owner', 'opening_stock_added']));
    }
};
