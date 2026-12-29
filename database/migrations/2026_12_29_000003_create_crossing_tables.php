<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Crossings: the same person across events (trips, restaurant bills), and several events settled
 * together with as few transfers as possible.
 *
 * Events and their members live in other modules, so they are pointed at by "source" + id and without a
 * foreign key: whatever no longer exists is ignored when read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crossing_people', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            // null = no link. 40 random characters: the only key of /g/{token}.
            $table->string('access_token', 40)->nullable()->unique();
            $table->timestamps();
        });

        // Who each participant of a trip, or diner of a bill, is.
        Schema::create('crossing_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('person_id')->constrained('crossing_people')->cascadeOnDelete();
            $table->string('source', 20);
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('member_id');
            $table->timestamps();

            $table->unique(['source', 'member_id']);
            $table->index(['source', 'event_id']);
        });

        Schema::create('crossings', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->char('currency', 3);
            // null = still being paid. Once everybody has paid, its events are left at zero.
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('crossing_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('crossing_id')->constrained('crossings')->cascadeOnDelete();
            $table->string('source', 20);
            $table->unsignedBigInteger('event_id');

            $table->unique(['crossing_id', 'source', 'event_id']);
            $table->index(['source', 'event_id']);
        });

        // "Carol pays Nelson": whom somebody pays, chosen by hand. The amount is always worked out.
        Schema::create('crossing_choices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('crossing_id')->constrained('crossings')->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('crossing_people')->cascadeOnDelete();
            $table->foreignId('to_person_id')->constrained('crossing_people')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['crossing_id', 'person_id']);
        });

        // Money that really moved between two people to settle a crossing.
        Schema::create('crossing_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('crossing_id')->constrained('crossings')->cascadeOnDelete();
            $table->foreignId('from_person_id')->constrained('crossing_people')->restrictOnDelete();
            $table->foreignId('to_person_id')->constrained('crossing_people')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->date('paid_on');
            $table->string('note')->nullable();
            $table->timestamps();
        });

        // The lines a closed crossing writes in each event to leave it at zero. No money moved with them.
        foreach (['trip_payments', 'dining_payments'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->unsignedBigInteger('crossing_id')->nullable()->index());
        }
    }

    public function down(): void
    {
        foreach (['trip_payments', 'dining_payments'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['crossing_id']);
                $table->dropColumn('crossing_id');
            });
        }

        foreach (['crossing_payments', 'crossing_choices', 'crossing_events', 'crossings', 'crossing_members', 'crossing_people'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
