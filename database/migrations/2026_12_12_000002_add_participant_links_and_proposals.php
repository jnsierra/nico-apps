<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Trips: a personal link per participant, and what they send through it waiting for approval. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_participants', function (Blueprint $table) {
            // Random token of the participant's own page (/p/{token}); null = no link.
            $table->string('access_token', 64)->nullable()->unique()->after('is_fund');
        });

        // An expense or a payment a participant reported. It is not in the accounts: approving it
        // creates the real trip_expenses / trip_payments row.
        Schema::create('trip_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained('trips')->cascadeOnDelete();
            // Who sent it (the owner of the link).
            $table->foreignId('participant_id')->constrained('trip_participants')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('status', 20)->default('pending');
            $table->date('happened_on');
            $table->string('description')->nullable();
            $table->string('category', 30)->nullable();
            // Who paid the expense, or who handed over the money of a payment.
            $table->foreignId('from_participant_id')->constrained('trip_participants')->cascadeOnDelete();
            // Payments only: who received it.
            $table->foreignId('to_participant_id')->nullable()->constrained('trip_participants')->cascadeOnDelete();
            // Always in the trip's base currency.
            $table->decimal('amount', 14, 2);
            // Expenses only: participant id => how many people they pay for in this expense ("1.50");
            // null = everybody with their trip weight.
            $table->json('split')->nullable();
            $table->text('notes')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            // One per rendered form: sending the same form twice creates one row.
            $table->string('nonce', 40)->unique();
            $table->timestamps();

            $table->index(['trip_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_proposals');
        Schema::table('trip_participants', function (Blueprint $table) {
            $table->dropUnique(['access_token']);
            $table->dropColumn('access_token');
        });
    }
};
