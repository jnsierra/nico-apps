<?php

namespace App\Modules\Crossings\Models;

use Illuminate\Database\Eloquent\Model;

/** Whom somebody pays in a crossing, chosen by hand. How much is always worked out (CrossingPlan). */
class Choice extends Model
{
    protected $table = 'crossing_choices';

    protected $fillable = ['person_id', 'to_person_id'];
}
