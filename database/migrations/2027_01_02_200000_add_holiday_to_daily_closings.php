<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Why the business was shut on a day closed as a holiday; empty on every
 * ordinary close. Such a day is in the chain like any other, but nobody
 * counted a drawer for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_closings', function (Blueprint $table) {
            $table->string('holiday', 120)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('daily_closings', fn (Blueprint $table) => $table->dropColumn('holiday'));
    }
};
