<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which optional columns a business leaves off its A4 invoice. Stored as the
 * ones hidden, so a column added later shows until someone hides it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->json('invoice_hidden_columns')->nullable()->after('invoice_warranty');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', fn (Blueprint $t) => $t->dropColumn('invoice_hidden_columns'));
    }
};
