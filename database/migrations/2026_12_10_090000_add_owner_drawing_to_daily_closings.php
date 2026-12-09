<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cash the owner took out on the day, kept with the day's other closing figures. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_closings', function (Blueprint $table) {
            $table->decimal('owner_drawing', 18, 2)->default(0)->after('company_payments');
        });
    }

    public function down(): void
    {
        Schema::table('daily_closings', fn (Blueprint $t) => $t->dropColumn('owner_drawing'));
    }
};
