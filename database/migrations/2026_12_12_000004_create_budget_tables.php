<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Budget module: the monthly budget of the household and what is really spent each month. */
return new class extends Migration
{
    public function up(): void
    {
        // Whose money it is. Names, not users.
        Schema::create('budget_people', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->decimal('monthly_income', 14, 2)->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // The user's own words ("Hogar", "Mia"…): rows, not an enum.
        Schema::create('budget_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // One line of the monthly budget. There is one budget, the same for every month.
        Schema::create('budget_items', function (Blueprint $table) {
            $table->id();
            $table->string('description');
            $table->decimal('units', 8, 2)->default(1);
            $table->decimal('unit_amount', 14, 2);
            // units × unit_amount; the model calculates it.
            $table->decimal('amount', 14, 2);
            $table->string('kind', 20);
            // null = shared by everybody ("Ambos").
            $table->foreignId('person_id')->nullable()->constrained('budget_people')->restrictOnDelete();
            $table->foreignId('category_id')->constrained('budget_categories')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('budget_expenses', function (Blueprint $table) {
            $table->id();
            $table->date('spent_on');
            // The month it is charged to, "2026-06". Not always the month of spent_on: the month starts on payday.
            $table->char('period', 7);
            $table->string('description');
            $table->foreignId('category_id')->constrained('budget_categories')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->string('kind', 20);
            $table->foreignId('person_id')->nullable()->constrained('budget_people')->restrictOnDelete();
            // The budget line this pays, if any. Deleting the line keeps the expense.
            $table->foreignId('budget_item_id')->nullable()->constrained('budget_items')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['period', 'spent_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_expenses');
        Schema::dropIfExists('budget_items');
        Schema::dropIfExists('budget_categories');
        Schema::dropIfExists('budget_people');
    }
};
