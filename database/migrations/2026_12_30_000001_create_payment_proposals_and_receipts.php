<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payments reported from a personal link outside of trips (which have trip_proposals): of a crossing or
 * of a restaurant bill. And the receipt that can come with any payment reported from a link.
 */
return new class extends Migration
{
    private const WITH_RECEIPT = ['trip_proposals', 'trip_payments', 'dining_payments', 'crossing_payments'];

    public function up(): void
    {
        // Not in the accounts: approving one creates the real dining_payments / crossing_payments row.
        Schema::create('payment_proposals', function (Blueprint $table) {
            $table->id();
            // "dining" + bill id, or "crossing" + crossing id. No foreign key: they live in other modules.
            $table->string('source', 20);
            $table->unsignedBigInteger('target_id');
            // Who sent it (the owner of the link).
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            // Diners of the bill, or people in a crossing.
            $table->unsignedBigInteger('from_id');
            $table->unsignedBigInteger('to_id');
            $table->decimal('amount', 14, 2);
            $table->date('happened_on');
            $table->string('notes')->nullable();
            $table->string('receipt', 60)->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            // One per rendered form: sending the same form twice creates one row.
            $table->string('nonce', 40)->unique();
            $table->timestamps();

            $table->index(['source', 'target_id', 'status']);
        });

        // Name of the file in storage/app/private/receipts; see App\Support\Receipts.
        foreach (self::WITH_RECEIPT as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->string('receipt', 60)->nullable());
        }
    }

    public function down(): void
    {
        foreach (self::WITH_RECEIPT as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('receipt'));
        }

        Schema::dropIfExists('payment_proposals');
    }
};
