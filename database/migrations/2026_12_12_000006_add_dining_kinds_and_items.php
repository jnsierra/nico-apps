<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dining: two kinds of bill. "Americano" (even: by seats, or a fixed amount per diner) and itemized
 * (the invoice line by line, each line belonging to one or several diners). Only adds: the bills that
 * exist stay even and by seats.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_bills', function (Blueprint $table) {
            $table->string('kind', 20)->default('even')->after('name');
        });

        Schema::table('dining_diners', function (Blueprint $table) {
            // What this diner puts, exactly. null = by seats.
            $table->decimal('fixed_amount', 14, 2)->nullable()->after('seats');
        });

        Schema::create('dining_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained('dining_bills')->cascadeOnDelete();
            $table->string('description');
            $table->decimal('amount', 14, 2);
            // Taxes, service: split in equal parts among the diners who pay, whoever ate what.
            $table->boolean('is_common')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // Whose each line is. Several diners = equal parts.
        Schema::create('dining_item_diner', function (Blueprint $table) {
            $table->foreignId('item_id')->constrained('dining_items')->cascadeOnDelete();
            $table->foreignId('diner_id')->constrained('dining_diners')->cascadeOnDelete();
            $table->primary(['item_id', 'diner_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dining_item_diner');
        Schema::dropIfExists('dining_items');
        Schema::table('dining_diners', fn (Blueprint $table) => $table->dropColumn('fixed_amount'));
        Schema::table('dining_bills', fn (Blueprint $table) => $table->dropColumn('kind'));
    }
};
