<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use App\Models\Finance\Profile;
use App\Models\Finance\SocialSecurityEarning;

/**
 * A person's past Social Security earnings, saved whole: `earnings` is
 * year => amount, and a year left blank has no figure. Only years before
 * this one: the projector works out the rest from the income flows.
 */
class SaveSocialSecurityEarningsRequest extends FinanceRequest
{
    /** The first year Social Security earnings were indexed for. */
    private const FIRST_YEAR = 1951;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'person' => ['required', 'string', Rule::in(SocialSecurityEarning::PEOPLE)],
            'earnings' => ['present', 'array'],
            'earnings.*' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ];
    }

    /**
     * The rules that need the profile or the years given to judge.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->input('person') === 'spouse' && Profile::for($this->user())->spouse_birth_date === null) {
                    $validator->errors()->add('person', "Add your spouse's birth date on the Retirement Strategizer's Social Security tab before giving their earnings.");
                }

                foreach (array_keys((array) $this->input('earnings', [])) as $year) {
                    if (! ctype_digit((string) $year) || (int) $year < self::FIRST_YEAR || (int) $year >= now()->year) {
                        $validator->errors()->add('earnings', 'Earnings are kept for '.self::FIRST_YEAR.' through last year only.');

                        return;
                    }
                }
            },
        ];
    }
}
