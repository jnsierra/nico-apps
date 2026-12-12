<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dining module: one restaurant bill, who is at the table and who pays how much of it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dining_bills', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->date('eaten_on');
            $table->decimal('amount', 14, 2);
            // Added on top of `amount`; what is split is amount + tip.
            $table->decimal('tip', 14, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('dining_diners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained('dining_bills')->cascadeOnDelete();
            $table->string('name');
            // Somebody who does not pay has no part of the bill: it is divided among the seats of those who do.
            $table->boolean('pays')->default(true);
            // "Cupos": how many equal parts of the bill are theirs (2 = pays for two, 0.5 = half a part).
            $table->decimal('seats', 6, 2)->default(1);
            // Ticked by hand once they handed their money over. Does not change the split.
            $table->boolean('has_paid')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // "payer takes percent % of diner's part", on top of the payer's own seats.
        Schema::create('dining_covers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained('dining_bills')->cascadeOnDelete();
            $table->foreignId('payer_id')->constrained('dining_diners')->cascadeOnDelete();
            $table->foreignId('diner_id')->constrained('dining_diners')->cascadeOnDelete();
            $table->decimal('percent', 5, 2);
            $table->timestamps();

            $table->unique(['payer_id', 'diner_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dining_covers');
        Schema::dropIfExists('dining_diners');
        Schema::dropIfExists('dining_bills');
    }
};
