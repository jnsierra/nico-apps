<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transfers of the settlement that were fixed by hand ("Carol pays Nelson 600.000, not Diana").
 * They are an agreement, not money that moved: the rest of the settlement is computed around them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trip_planned_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->foreignId('from_participant_id')->constrained('trip_participants')->restrictOnDelete();
            $table->foreignId('to_participant_id')->constrained('trip_participants')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_planned_transfers');
    }
};
