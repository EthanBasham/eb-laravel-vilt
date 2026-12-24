<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\Profile;

/**
 * An age to try retiring at on an Operation Plan, from now until a year
 * before the plan ends.
 */
class ReachPlanAgeRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $profile = Profile::for($this->user());

        return [
            'retirement_age' => ['required', 'integer', "min:{$profile->age}", 'max:'.max($profile->age, $profile->life_expectancy - 1)],
        ];
    }
}
