<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Validator;
use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\Outlook;

/**
 * The whole Roth report, replaced: each strategy named on each outlook
 * named, and nothing else.
 */
class ReplaceReportRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'strategies' => ['required', 'array', 'min:1'],
            'strategies.*' => ['integer', 'distinct', $this->owned(ConversionStrategy::class)],
            // Null is the income and expenses as entered.
            'outlooks' => ['required', 'array', 'min:1'],
            'outlooks.*' => ['nullable', 'integer', 'distinct', $this->owned(Outlook::class)],
        ];
    }

    /**
     * The report holds so many columns, and these are one for each strategy
     * on each outlook.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $most = (int) config('finance.conversion_comparison.max');
                $strategies = count((array) $this->input('strategies'));
                $outlooks = count((array) $this->input('outlooks'));

                if ($strategies * $outlooks > $most) {
                    $validator->errors()->add('strategies', "No more than {$most} can be in the report at once: {$strategies} strategies on {$outlooks} outlooks is ".$strategies * $outlooks.'.');
                }
            },
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'strategies.required' => 'Pick at least one strategy for the report.',
            'outlooks.required' => 'Pick at least one outlook to run them on.',
        ];
    }
}
