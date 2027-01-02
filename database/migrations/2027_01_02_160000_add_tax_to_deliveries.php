<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Tax on a supplier's bill.
 *
 * Each line carries its own share in rupees, so the bill, the stock and every
 * report read the same figure. `tax_percent` is kept only when the tax was
 * entered as a percentage: empty beside a taxed line means an amount was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('tax_percent', 6, 3)->nullable()->after('discount_percent');
        });

        Schema::table('order_receipt_lines', function (Blueprint $table) {
            $table->decimal('tax', 18, 2)->default(0)->after('discount_percent');
        });
    }

    public function down(): void
    {
        Schema::table('order_receipt_lines', fn (Blueprint $table) => $table->dropColumn('tax'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('tax_percent'));
    }
};
