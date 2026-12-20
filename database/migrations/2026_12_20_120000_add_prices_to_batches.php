<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * One product, batches at different prices.
 *
 * A batch normally sells at its product's price. These say when it does not:
 * the MRP and trade price printed on that batch, and whether it is costed at
 * its own rate. Empty means "the product's, whatever that is now", which is
 * what every batch in stock means today, so nothing changes on upgrade.
 *
 * A product can then be on a bill twice, once at each price, so a movement
 * also says which line of the bill it was for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('mrp', 18, 2)->nullable()->after('unit_cost');
            $table->decimal('trade_price', 18, 2)->nullable()->after('mrp');
            $table->boolean('own_cost')->default(false)->after('trade_price');
            $table->foreignId('pos_bill_line_id')->nullable()->after('source_id')->constrained('pos_bill_lines')->nullOnDelete();
        });

        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT chk_stock_movements_prices CHECK (
            (mrp IS NULL OR mrp >= 0) AND (trade_price IS NULL OR trade_price >= 0)
        )');

        // As printed on what arrived.
        Schema::table('order_receipt_lines', function (Blueprint $table) {
            $table->decimal('mrp', 18, 2)->nullable()->after('rate');
            $table->decimal('trade_price', 18, 2)->nullable()->after('mrp');
        });
    }

    public function down(): void
    {
        Schema::table('order_receipt_lines', fn (Blueprint $table) => $table->dropColumn(['mrp', 'trade_price']));

        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT chk_stock_movements_prices');

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pos_bill_line_id');
            $table->dropColumn(['mrp', 'trade_price', 'own_cost']);
        });
    }
};
