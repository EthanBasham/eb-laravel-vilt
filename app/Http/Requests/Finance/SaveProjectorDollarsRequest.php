<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;

/**
 * Which dollars every projector shows its figures in, kept on the profile.
 */
class SaveProjectorDollarsRequest extends FinanceRequest
{
    /** The choices, as the projectors read them. */
    public const CHOICES = ['today', 'each_year'];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'dollars' => ['required', 'string', Rule::in(self::CHOICES)],
        ];
    }
}
