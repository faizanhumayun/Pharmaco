<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The logo a business prints on its bills.
 *
 * Kept in the database, not as a file, so it goes wherever the books go: into
 * a backup, to the online copy, onto a replacement computer. In a table of its
 * own so that reading a business never carries the picture along.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_logos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->unique()->constrained()->cascadeOnDelete();
            // A small picture, ready to print: "data:image/png;base64,…".
            $table->mediumText('image');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_logos');
    }
};
