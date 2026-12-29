<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One list of people for the whole app. Participants and diners point at it instead of being mapped to
 * it afterwards; what was already mapped is kept. Whoever was not stays without a person until the owner
 * says who they are: the same name does not prove it is the same person.
 */
return new class extends Migration
{
    private const MEMBERS = ['trip' => ['trip_participants', 'trip_id'], 'dining' => ['dining_diners', 'bill_id']];

    public function up(): void
    {
        Schema::rename('crossing_people', 'people');

        foreach (self::MEMBERS as $source => [$name]) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('person_id')->nullable()->constrained('people')->restrictOnDelete());

            foreach (DB::table('crossing_members')->where('source', $source)->get() as $row) {
                $member = DB::table($name)->where('id', $row->member_id);
                $member->clone()->update(['person_id' => $row->person_id]);
                // A person has one name everywhere. The common fund keeps its own.
                ($source === 'trip' ? $member->where('is_fund', false) : $member)
                    ->update(['name' => DB::table('people')->where('id', $row->person_id)->value('name')]);
            }
        }

        Schema::drop('crossing_members');
    }

    public function down(): void
    {
        Schema::create('crossing_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $table->string('source', 20);
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('member_id');
            $table->timestamps();

            $table->unique(['source', 'member_id']);
            $table->index(['source', 'event_id']);
        });

        foreach (self::MEMBERS as $source => [$name, $event]) {
            foreach (DB::table($name)->whereNotNull('person_id')->get() as $row) {
                DB::table('crossing_members')->insert(['person_id' => $row->person_id, 'source' => $source, 'event_id' => $row->{$event}, 'member_id' => $row->id]);
            }
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('person_id'));
        }

        Schema::rename('people', 'crossing_people');
    }
};
