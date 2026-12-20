<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The bill on somebody's till that has not been saved yet.
 *
 * Not a sale: no stock, no money, nothing posted. It is what is on the POS
 * screen, kept so that closing the window does not lose it. One per person,
 * and removed once the bill is saved or cleared.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unfinished_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The bill as it stands, exactly as the till wrote it.
            $table->longText('payload');
            $table->timestamps();

            $table->unique(['business_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unfinished_bills');
    }
};
