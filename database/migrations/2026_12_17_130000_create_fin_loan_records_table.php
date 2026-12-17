<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One record for each loan taken out — the original, and each refinance —
 * every one with its own dates, amount, rate, payment and term. Before, the
 * original was split between the holding (its dates and amount) and its first
 * refinance (`old_rate`, `old_payment`), and the latest between the refinance
 * (dates and amount) and the holding (rate and payment).
 *
 * The holding keeps what is true of the debt today, its balance above all. Its
 * `annual_rate` and `monthly_contribution` are null on a loan with records,
 * which reads them from its latest; a card or a HELOC still has its own.
 */
return new class extends Migration
{
    /** The types with records, as config has them now. */
    private const TYPES = ['mortgage', 'auto_loan', 'student_loan', 'personal_loan', 'other_liability'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_loan_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('holding_id')->constrained('fin_holdings')->cascadeOnDelete();

            // Null only on an original whose details were never entered.
            $table->date('closed_on')->nullable();
            $table->date('first_payment_on')->nullable();
            $table->decimal('amount', 15, 2)->nullable();
            $table->decimal('annual_rate', 7, 3)->default(0);
            // Principal and interest, a month.
            $table->decimal('payment', 15, 2)->default(0);
            $table->unsignedSmallInteger('term_months')->nullable();
            $table->decimal('loan_costs', 15, 2)->default(0);

            // What only a refinance has: the loan before paid off, and cash
            // taken out, with where it was paid in.
            $table->decimal('payoff_amount', 15, 2)->nullable();
            $table->decimal('cash_out', 15, 2)->default(0);
            $table->decimal('cash_out_rental_percent', 5, 2)->default(100);
            $table->foreignId('account_id')->nullable()->constrained('fin_holdings')->nullOnDelete();

            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['holding_id', 'closed_on']);
        });

        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->decimal('annual_rate', 7, 3)->nullable()->default(0)->change();
            $table->decimal('monthly_contribution', 15, 2)->nullable()->default(0)->change();
        });

        $refinances = DB::table('fin_refinances')->orderBy('closed_on')->orderBy('id')->get()->groupBy('holding_id');

        DB::table('fin_holdings')->where('side', 'liability')->orderBy('id')->get()
            ->filter(fn (object $loan): bool => in_array($loan->type, self::TYPES, true) || $refinances->has($loan->id))
            ->each(function (object $loan) use ($refinances): void {
                $history = $refinances->get($loan->id, new Collection)->values();
                // Each one's rate and payment are what the next replaced, or
                // the loan's own for the latest.
                $terms = fn (int $next): array => [
                    'annual_rate' => $history[$next]->old_rate ?? $loan->annual_rate,
                    'payment' => $history[$next]->old_payment ?? $loan->monthly_contribution,
                ];

                DB::table('fin_loan_records')->insert([
                    'user_id' => $loan->user_id,
                    'holding_id' => $loan->id,
                    'closed_on' => $loan->closed_on,
                    'first_payment_on' => $loan->first_payment_on,
                    'amount' => $loan->original_amount,
                    'term_months' => $loan->term_months,
                    ...$terms(0),
                    'created_at' => $loan->created_at,
                    'updated_at' => $loan->updated_at,
                ]);

                foreach ($history as $index => $refinance) {
                    DB::table('fin_loan_records')->insert([
                        'user_id' => $refinance->user_id,
                        'holding_id' => $loan->id,
                        'closed_on' => $refinance->closed_on,
                        'first_payment_on' => $refinance->first_payment_on,
                        'amount' => $refinance->new_amount,
                        'term_months' => $refinance->term_months,
                        ...$terms($index + 1),
                        'loan_costs' => $refinance->loan_costs,
                        'payoff_amount' => $refinance->payoff_amount,
                        'cash_out' => $refinance->cash_out,
                        'cash_out_rental_percent' => $refinance->cash_out_rental_percent,
                        'account_id' => $refinance->account_id,
                        'notes' => $refinance->notes,
                        'created_at' => $refinance->created_at,
                        'updated_at' => $refinance->updated_at,
                    ]);
                }

                DB::table('fin_holdings')->where('id', $loan->id)->update(['annual_rate' => null, 'monthly_contribution' => null]);
            });

        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->dropColumn(['closed_on', 'first_payment_on', 'original_amount', 'term_months']);
        });

        Schema::drop('fin_refinances');
    }

    /**
     * Reverse the migrations. An original's costs and notes, which it had
     * nowhere to keep before, are lost.
     */
    public function down(): void
    {
        Schema::create('fin_refinances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('holding_id')->constrained('fin_holdings')->cascadeOnDelete();
            $table->foreignId('account_id')->nullable()->constrained('fin_holdings')->nullOnDelete();
            $table->date('closed_on');
            $table->date('first_payment_on');
            $table->decimal('old_rate', 7, 3);
            $table->decimal('old_payment', 15, 2);
            $table->decimal('payoff_amount', 15, 2);
            $table->decimal('new_amount', 15, 2);
            $table->unsignedSmallInteger('term_months')->nullable();
            $table->decimal('cash_out', 15, 2)->default(0);
            $table->decimal('cash_out_rental_percent', 5, 2)->default(100);
            $table->decimal('loan_costs', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['holding_id', 'closed_on']);
        });

        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->date('closed_on')->nullable();
            $table->date('first_payment_on')->nullable();
            $table->decimal('original_amount', 15, 2)->nullable();
            $table->unsignedSmallInteger('term_months')->nullable();
        });

        DB::table('fin_loan_records')->orderByRaw('closed_on is not null')->orderBy('closed_on')->orderBy('id')->get()->groupBy('holding_id')
            ->each(function (Collection $records, int $holdingId): void {
                $records = $records->values();

                DB::table('fin_holdings')->where('id', $holdingId)->update([
                    'annual_rate' => $records->last()->annual_rate,
                    'monthly_contribution' => $records->last()->payment,
                    'closed_on' => $records[0]->closed_on,
                    'first_payment_on' => $records[0]->first_payment_on,
                    'original_amount' => $records[0]->amount,
                    'term_months' => $records[0]->term_months,
                ]);

                foreach ($records->slice(1) as $index => $record) {
                    DB::table('fin_refinances')->insert([
                        'user_id' => $record->user_id,
                        'holding_id' => $holdingId,
                        'account_id' => $record->account_id,
                        'closed_on' => $record->closed_on,
                        'first_payment_on' => $record->first_payment_on,
                        'old_rate' => $records[$index - 1]->annual_rate,
                        'old_payment' => $records[$index - 1]->payment,
                        'payoff_amount' => $record->payoff_amount ?? 0,
                        'new_amount' => $record->amount ?? 0,
                        'term_months' => $record->term_months,
                        'cash_out' => $record->cash_out,
                        'cash_out_rental_percent' => $record->cash_out_rental_percent,
                        'loan_costs' => $record->loan_costs,
                        'notes' => $record->notes,
                        'created_at' => $record->created_at,
                        'updated_at' => $record->updated_at,
                    ]);
                }
            });

        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->decimal('annual_rate', 7, 3)->nullable(false)->default(0)->change();
            $table->decimal('monthly_contribution', 15, 2)->nullable(false)->default(0)->change();
        });

        Schema::drop('fin_loan_records');
    }
};
