<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Budget: a person has several incomes (a contract, a rent…), each in its own currency. They replace
 * the single monthly_income of budget_people, whose value is kept as a first income in pesos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_incomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('person_id')->constrained('budget_people')->cascadeOnDelete();
            $table->string('description', 120);
            $table->decimal('amount', 14, 2);
            $table->char('currency', 3)->default('COP');
            // Pesos for one unit of the currency; 1 in pesos. Typed by hand and changed when the user wants.
            // Two decimals, like any amount in pesos: it is typed in a money field.
            $table->decimal('exchange_rate', 14, 2)->default(1);
            // amount × exchange_rate; the model calculates it.
            $table->decimal('base_amount', 14, 2);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // No model here: its hooks do not run in a migration, so every column is written out.
        foreach (DB::table('budget_people')->where('monthly_income', '>', 0)->orderBy('id')->get() as $person) {
            DB::table('budget_incomes')->insert([
                'person_id' => $person->id, 'description' => 'Ingreso', 'amount' => $person->monthly_income,
                'currency' => 'COP', 'exchange_rate' => 1, 'base_amount' => $person->monthly_income,
                'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Schema::table('budget_people', fn (Blueprint $table) => $table->dropColumn('monthly_income'));
    }

    public function down(): void
    {
        Schema::table('budget_people', fn (Blueprint $table) => $table->decimal('monthly_income', 14, 2)->default(0)->after('name'));

        foreach (DB::table('budget_incomes')->selectRaw('person_id, SUM(base_amount) AS total')->groupBy('person_id')->get() as $row) {
            DB::table('budget_people')->where('id', $row->person_id)->update(['monthly_income' => $row->total]);
        }

        Schema::dropIfExists('budget_incomes');
    }
};
