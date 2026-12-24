<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Trips: an expense paid by several people, each with what they put in. */
return new class extends Migration
{
    public function up(): void
    {
        // No rows = trip_expenses.paid_by_id paid it all. With rows (two or more) they add up to the
        // expense, and paid_by_id is whoever put in the most.
        Schema::create('trip_expense_payers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_id')->constrained('trip_expenses')->cascadeOnDelete();
            $table->foreignId('participant_id')->constrained('trip_participants')->restrictOnDelete();
            // In the currency of the expense.
            $table->decimal('amount', 14, 2);

            $table->unique(['expense_id', 'participant_id']);
        });

        Schema::table('trip_proposals', function (Blueprint $table) {
            // Expenses only: participant id => what they put in ("60000.00"); null = from_participant_id paid it all.
            $table->json('payers')->nullable()->after('split');
        });
    }

    public function down(): void
    {
        Schema::table('trip_proposals', fn (Blueprint $table) => $table->dropColumn('payers'));
        Schema::dropIfExists('trip_expense_payers');
    }
};
