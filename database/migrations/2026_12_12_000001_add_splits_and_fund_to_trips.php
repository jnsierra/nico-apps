<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** "Repartir platas": expenses split by exact amounts or percentages, and the trip's common fund. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_expenses', function (Blueprint $table) {
            // How the rows of trip_expense_shares are read: weights | amounts | percent (App\...\SplitMode).
            $table->string('split_mode', 10)->default('weights')->after('base_amount');
        });

        Schema::table('trip_expense_shares', function (Blueprint $table) {
            // Wide enough for an amount: the column holds people, a percentage or money, by split_mode.
            $table->decimal('weight', 14, 2)->change();
        });

        Schema::table('trip_participants', function (Blueprint $table) {
            // The common fund ("bolsa") is one more participant that never consumes: weight 0.
            $table->boolean('is_fund')->default(false)->after('is_me');
        });
    }

    public function down(): void
    {
        Schema::table('trip_participants', fn (Blueprint $table) => $table->dropColumn('is_fund'));
        Schema::table('trip_expense_shares', fn (Blueprint $table) => $table->decimal('weight', 6, 2)->change());
        Schema::table('trip_expenses', fn (Blueprint $table) => $table->dropColumn('split_mode'));
    }
};
