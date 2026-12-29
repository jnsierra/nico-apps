<?php

namespace Database\Seeders;

use App\Models\Person;
use App\Modules\Trips\Enums\ExpenseCategory;
use App\Modules\Trips\Enums\PaymentMethod;
use App\Modules\Trips\Models\Expense;
use App\Modules\Trips\Models\Trip;
use Illuminate\Database\Seeder;

/**
 * The "Paipa 2026" spreadsheet, as it was on 2026-12-11: three expenses and five participants.
 * Local sample data (make seed) and the fixture of the settlement tests. Never runs in production.
 * The payment of its second sheet (Nicolás → Diana, 405.250) is left out on purpose: register it
 * from the settlement screen.
 *
 * It copies the spreadsheet as is, including the 620.300 "transfer from Nico to Nelson" entered there as
 * an expense. If that money was part of the 1.240.600 Nelson paid, it is a payment, not an expense, and
 * the sheet counts it twice. Open question for the owner; the tests only assert that the app matches
 * the sheet.
 */
class PaipaSeeder extends Seeder
{
    public const NAME = 'Paipa 2026';

    public function run(): void
    {
        if (Trip::where('name', self::NAME)->exists()) {
            return;
        }

        $trip = Trip::create(['name' => self::NAME, 'start_date' => '2026-12-20', 'end_date' => '2026-12-23', 'base_currency' => 'COP']);

        $people = [];
        foreach ([['Nicolás', 2, true], ['Diana', 2.25, false], ['Nelson', 1.25, false], ['Eliana', 1.25, false], ['Carol', 1.25, false]] as [$name, $weight, $isMe]) {
            $people[$name] = $trip->participants()->create(['person_id' => Person::firstOrCreate(['name' => $name])->id, 'weight' => $weight, 'is_me' => $isMe]);
        }

        $expenses = [
            ['2026-11-23', 'Pago de la reservación del hotel Diani', 'Diana', PaymentMethod::CreditCard, 'Reservación del 20 al 23 de diciembre', '2241300'],
            ['2026-11-23', 'Pago ajuste de reservación Nelson', 'Nicolás', PaymentMethod::Transfer, 'Transferencia de Nico a Nelson para pagar', '620300'],
            ['2026-11-22', 'Pago reservación del hotel Nelson', 'Nelson', PaymentMethod::CreditCard, 'Reservación del 21 al 23 de diciembre', '1240600'],
        ];

        foreach ($expenses as [$date, $description, $paidBy, $method, $notes, $amount]) {
            (new Expense(['trip_id' => $trip->id]))->saveWithShares([
                'spent_on' => $date,
                'description' => $description,
                'category' => ExpenseCategory::Lodging,
                'paid_by_id' => $people[$paidBy]->id,
                'payment_method' => $method,
                'notes' => $notes,
                'amount' => $amount,
                'currency' => 'COP',
            ]);
        }
    }
}
