<?php

namespace App\Http\Requests\Finance;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Validator;
use App\Models\Finance\Holding;
use App\Models\Finance\LoanRecord;
use App\Models\Finance\OwnedModel;

/**
 * Base for the Financial Fleet form requests: the rules more than one of
 * them needs.
 */
abstract class FinanceRequest extends FormRequest
{
    /**
     * An id that has to be one of the signed-in user's own rows of a model.
     * Every id taken from input goes through this, so that nobody can point
     * a record of theirs at somebody else's; further `where`s can be chained
     * onto what it returns.
     *
     * @param  class-string<OwnedModel>  $model
     */
    protected function owned(string $model): Exists
    {
        return Rule::exists((new $model)->getTable(), 'id')->where('user_id', $this->user()->id);
    }

    /**
     * The rules for a loan record's dates, amount and term: all optional, but
     * a closing date and a first payment go together.
     *
     * @param  string  $prefix  What its fields are nested under: "loan.".
     * @return array<string, list<mixed>>
     */
    protected function loanRules(string $prefix = ''): array
    {
        return [
            "{$prefix}closed_on" => ['nullable', "required_with:{$prefix}first_payment_on", 'date', 'before_or_equal:today'],
            "{$prefix}first_payment_on" => ['nullable', "required_with:{$prefix}closed_on", 'date', ...($this->filled("{$prefix}closed_on") ? ["after:{$prefix}closed_on"] : [])],
            "{$prefix}amount" => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            "{$prefix}term_months" => ['nullable', 'integer', 'between:1,600'],
        ];
    }

    /**
     * Checks that a loan record's closing fits among the loan's others: the
     * original before every refinance, and one refinance a day.
     *
     * @param  LoanRecord|null  $record  The record being changed, or null for a new refinance.
     */
    protected function validateClosing(Validator $validator, Holding $loan, ?LoanRecord $record): void
    {
        $closedOn = $this->date('closed_on');
        $others = $loan->loanRecords->reject(fn (LoanRecord $other): bool => $record !== null && $other->is($record));

        // Another user's loan is the controller's to refuse, with nothing said of it here.
        if ($closedOn === null || ! $loan->isOwnedBy($this->user())) {
            return;
        }

        if ($record !== null && $record->previous() === null) {
            if ($others->contains(fn (LoanRecord $refinance): bool => $refinance->closed_on->lte($closedOn))) {
                $validator->errors()->add('closed_on', 'The original loan closed before its first refinance did.');
            }

            return;
        }

        $original = $loan->loanRecords->first();

        if ($original?->closed_on?->gte($closedOn)) {
            $validator->errors()->add('closed_on', 'A refinance closes after the original loan did, on '.$original->closed_on->format('M j, Y').'.');
        } elseif ($others->contains(fn (LoanRecord $other): bool => $other->closed_on?->isSameDay($closedOn) ?? false)) {
            $validator->errors()->add('closed_on', 'This loan already has a refinance closing that day.');
        }
    }

    /**
     * Checks the keys of `overrides`, which are the years being pinned and
     * which a per-field rule cannot see: each has to be a year from this one
     * on. Says whether they passed, so a caller can stop there.
     *
     * @param  string  $noun  What a pinned year is given: "an amount", "a value".
     */
    protected function validatePinnedYears(Validator $validator, string $noun): bool
    {
        $overrides = $this->input('overrides');

        if (! is_array($overrides)) {
            return false;
        }

        foreach (array_keys($overrides) as $year) {
            if (! ctype_digit((string) $year) || (int) $year < now()->year || (int) $year > now()->year + 150) {
                $validator->errors()->add('overrides', "Only a year from this one on can be given {$noun} of its own.");

                return false;
            }
        }

        return true;
    }
}
