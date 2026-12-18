<?php

namespace App\Http\Requests\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;
use App\Models\Finance\Flow;
use App\Models\Finance\IncomeDeferral;

/**
 * An income's payments held back over some months and paid on a later day,
 * recorded or changed.
 */
class SaveIncomeDeferralRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $buckets = collect(config('finance.flow_categories.income'))->filter(fn (array $category): bool => $category['itemized'] ?? false)->keys()->all();

        return [
            // One of the user's own recurring incomes: a one-time amount is
            // simply dated, and a bucket's items are one-time.
            'flow_id' => ['required', 'integer', $this->owned(Flow::class)->where('direction', 'income')->whereNot('frequency', 'once')->whereNotIn('category', $buckets)],
            'from_month' => ['required', 'date_format:Y-m'],
            'through_month' => ['required', 'date_format:Y-m', 'after_or_equal:from_month'],
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Paid no earlier than the last month it holds, and holding no month
     * another of the income's deferrals already holds — a payment is held
     * once.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $attributes = $this->deferralAttributes();

            if ($attributes['paid_on'] < $attributes['through_month']) {
                $validator->errors()->add('paid_on', 'Pay it no earlier than the last month it holds.');

                return;
            }

            $deferral = $this->route('deferral');
            $overlaps = IncomeDeferral::query()->where('flow_id', $attributes['flow_id'])
                ->when($deferral instanceof IncomeDeferral, fn ($query) => $query->whereKeyNot($deferral->id))
                ->whereDate('from_month', '<=', $attributes['through_month'])
                ->whereDate('through_month', '>=', $attributes['from_month'])
                ->exists();

            if ($overlaps) {
                $validator->errors()->add('from_month', 'Another deferral of this income already holds some of these months.');
            }
        }];
    }

    /**
     * What is saved: the months as their first days.
     *
     * @return array{flow_id: int, from_month: string, through_month: string, paid_on: string, notes: string|null}
     */
    public function deferralAttributes(): array
    {
        $month = fn (string $key): string => Carbon::createFromFormat('!Y-m', $this->input($key))->toDateString();

        return [
            'flow_id' => (int) $this->input('flow_id'),
            'from_month' => $month('from_month'),
            'through_month' => $month('through_month'),
            'paid_on' => $this->input('paid_on'),
            'notes' => $this->input('notes'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'flow_id.exists' => 'Pick one of your recurring incomes.',
            'through_month.after_or_equal' => 'End on or after the first month held.',
        ];
    }
}
