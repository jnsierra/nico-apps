<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Trips: the same accounts also serve an event (a dinner, a party). What already exists is a trip. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trips', fn (Blueprint $table) => $table->string('kind', 20)->default('trip')->after('name'));
    }

    public function down(): void
    {
        Schema::table('trips', fn (Blueprint $table) => $table->dropColumn('kind'));
    }
};
