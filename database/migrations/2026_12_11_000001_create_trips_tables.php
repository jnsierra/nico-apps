<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Trips module: shared expenses of a trip and who owes whom. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trips', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->char('base_currency', 3)->default('COP');
            // Random token of the read-only page (/v/{token}); null = link switched off.
            $table->string('share_token', 64)->nullable()->unique();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('trip_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->string('name');
            // How many "people" this participant pays for: 2, 2.25 (two adults and a child at 25 %)…
            $table->decimal('weight', 6, 2)->default(1);
            $table->boolean('is_me')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('trip_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->date('spent_on');
            $table->string('description');
            $table->string('category', 30);
            $table->foreignId('paid_by_id')->constrained('trip_participants')->restrictOnDelete();
            $table->string('payment_method', 30)->nullable();
            $table->text('notes')->nullable();
            $table->decimal('amount', 14, 2);
            $table->char('currency', 3);
            // 1 unit of `currency` in the trip's base currency; 1 when they are the same.
            $table->decimal('exchange_rate', 14, 6)->default(1);
            $table->decimal('base_amount', 14, 2);
            $table->timestamps();

            $table->index(['trip_id', 'spent_on']);
        });

        // No rows = the expense is split among everybody by their trip weight.
        Schema::create('trip_expense_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_id')->constrained('trip_expenses')->cascadeOnDelete();
            $table->foreignId('participant_id')->constrained('trip_participants')->restrictOnDelete();
            $table->decimal('weight', 6, 2);
            $table->unique(['expense_id', 'participant_id']);
        });

        // Money handed from one participant to another to settle up. Always in the base currency.
        Schema::create('trip_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->date('paid_on');
            $table->foreignId('from_participant_id')->constrained('trip_participants')->restrictOnDelete();
            $table->foreignId('to_participant_id')->constrained('trip_participants')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_payments');
        Schema::dropIfExists('trip_expense_shares');
        Schema::dropIfExists('trip_expenses');
        Schema::dropIfExists('trip_participants');
        Schema::dropIfExists('trips');
    }
};
