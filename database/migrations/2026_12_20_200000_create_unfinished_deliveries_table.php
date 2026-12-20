<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A delivery somebody has begun to enter and not saved yet.
 *
 * Not a record of anything that happened: no stock, no money, nothing posted.
 * It is what is on the Add stock screen, kept so that closing the window does
 * not lose it. One per person and company, and removed once it is saved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unfinished_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            // The screen as it stands, exactly as the screen wrote it.
            $table->longText('payload');
            $table->unsignedInteger('items')->default(0);
            $table->timestamps();

            $table->unique(['business_id', 'user_id', 'company_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unfinished_deliveries');
    }
};
