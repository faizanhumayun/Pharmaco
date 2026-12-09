<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a distributor's A4 invoice carries besides the money: the drug
 * licences on both sides, the warranty the law asks for, the batch each line
 * came out of and who booked the order. All of it is printed matter; none of
 * it is a figure in the books.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('drug_licence_no', 60)->nullable()->after('ntn');
            $table->date('drug_licence_expires_on')->nullable()->after('drug_licence_no');
            $table->text('invoice_warranty')->nullable()->after('receipt_footer');
        });

        Schema::table('pharmacies', function (Blueprint $table) {
            $table->string('address', 255)->nullable()->after('area');
            $table->string('drug_licence_no', 60)->nullable()->after('address');
        });

        Schema::table('pos_bills', function (Blueprint $table) {
            $table->string('booker', 80)->nullable()->after('customer_name');
        });

        Schema::table('pos_bill_lines', function (Blueprint $table) {
            $table->string('batch_no', 40)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('pos_bill_lines', fn (Blueprint $t) => $t->dropColumn('batch_no'));
        Schema::table('pos_bills', fn (Blueprint $t) => $t->dropColumn('booker'));
        Schema::table('pharmacies', fn (Blueprint $t) => $t->dropColumn(['address', 'drug_licence_no']));
        Schema::table('businesses', fn (Blueprint $t) => $t->dropColumn(['drug_licence_no', 'drug_licence_expires_on', 'invoice_warranty']));
    }
};
