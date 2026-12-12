<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dining: the money that really moved. Who paid the restaurant (a deposit to book, the rest at the
 * table) and who gave money back to whom. Replaces the "already paid" tick, which said nothing about
 * who had put the money up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dining_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained('dining_bills')->cascadeOnDelete();
            // A diner with money on record cannot be removed from the bill.
            $table->foreignId('diner_id')->constrained('dining_diners')->restrictOnDelete();
            // null = paid to the restaurant; otherwise, money handed to another diner.
            $table->foreignId('to_diner_id')->nullable()->constrained('dining_diners')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->date('paid_on');
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::table('dining_diners', function (Blueprint $table) {
            $table->dropColumn('has_paid');
        });
    }

    public function down(): void
    {
        Schema::table('dining_diners', function (Blueprint $table) {
            $table->boolean('has_paid')->default(false);
        });

        Schema::dropIfExists('dining_payments');
    }
};
