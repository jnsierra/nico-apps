<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Budget: the relatives an expense is for (who was there), a personal link for a person of the
 * household, and what is sent from that link, which waits for the owner's approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The family: names to tick on an expense. Not budget_people: no income, no part of what is shared.
        Schema::create('budget_members', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // Who an expense was for. The expense is divided among them in equal parts.
        Schema::create('budget_expense_member', function (Blueprint $table) {
            $table->foreignId('expense_id')->constrained('budget_expenses')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('budget_members')->restrictOnDelete();
            $table->primary(['expense_id', 'member_id']);
        });

        // null = no link. 40 random characters: the only key of /h/{token}.
        Schema::table('budget_people', fn (Blueprint $table) => $table->string('access_token', 40)->nullable()->unique()->after('name'));

        // An expense sent from a personal link. It is not an expense until the owner approves it.
        Schema::create('budget_proposals', function (Blueprint $table) {
            $table->id();
            // Who sent it: taken from the link, never from the form.
            $table->foreignId('person_id')->constrained('budget_people')->cascadeOnDelete();
            $table->date('spent_on');
            $table->char('period', 7);
            $table->string('description');
            $table->foreignId('category_id')->nullable()->constrained('budget_categories')->nullOnDelete();
            $table->decimal('amount', 14, 2);
            $table->json('member_ids')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('review_note', 500)->nullable();
            // The expense it became, once approved.
            $table->foreignId('expense_id')->nullable()->constrained('budget_expenses')->nullOnDelete();
            // One per form shown: the same form sent twice is one proposal.
            $table->string('nonce', 40)->unique();
            $table->timestamps();

            $table->index(['person_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_proposals');
        Schema::table('budget_people', fn (Blueprint $table) => $table->dropColumn('access_token'));
        Schema::dropIfExists('budget_expense_member');
        Schema::dropIfExists('budget_members');
    }
};
