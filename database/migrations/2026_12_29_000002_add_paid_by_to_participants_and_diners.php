<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Trips and dining: "Nicolás puts up the money for Diana too". Null = everybody settles their own. */
return new class extends Migration
{
    private const TABLES = ['trip_participants', 'dining_diners'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('paid_by_id')->nullable()->constrained($name)->nullOnDelete());
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('paid_by_id'));
        }
    }
};
