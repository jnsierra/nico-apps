<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/** Sample data for local development only (make seed). Production starts empty. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([PaipaSeeder::class, BudgetSeeder::class]);
    }
}
