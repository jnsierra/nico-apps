<?php

namespace App\Modules\Trips\Enums;

/**
 * How an expense is divided. The rows of trip_expense_shares hold one number per participant and
 * this says what the number is. In every case the settlement divides the expense in proportion to
 * those numbers, so amounts and percentages need no arithmetic of their own.
 */
enum SplitMode: string
{
    /** People each one pays for. No rows = everybody, with the weights of the trip. */
    case Weights = 'weights';

    /** Exact money per participant, in the currency of the expense; adds up to the expense. */
    case Amounts = 'amounts';

    /** Percentage per participant; adds up to 100. */
    case Percent = 'percent';
}
