<?php

namespace App\Http\Requests\Finance;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Validator;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;

/**
 * Charges to approve together, split between expenses. The charges are the
 * user's own, posted, still up for review and all of one month (whose
 * actuals the parts go to); the parts are at least two expenses that hold
 * money of their own, and add up to the charges to the cent.
 */
class SplitTransactionsRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'distinct', $this->owned(BankTransaction::class)],
            'lines' => ['required', 'array', 'min:2', 'max:20'],
            'lines.*.flow_id' => ['required', 'integer', 'distinct', $this->owned(Flow::class)->where('direction', 'expense')],
            'lines.*.amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ids.*.exists' => 'A charge on this page is no longer there. Reload the page and try again.',
            'lines.min' => 'Split it between at least two expenses.',
            'lines.*.flow_id.required' => 'Pick an expense for every part.',
            'lines.*.flow_id.distinct' => 'Each expense can only be one part.',
            'lines.*.flow_id.exists' => 'A charge can only be split between your expenses.',
            'lines.*.amount.*' => 'Every part needs an amount above zero, in dollars and cents.',
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $charges = $this->charges();

                if (! $charges->every->is_open_charge) {
                    $validator->errors()->add('ids', 'Only posted charges still up for review can be split.');
                } elseif ($charges->unique(fn (BankTransaction $charge): string => $charge->month->format('Y-m'))->count() > 1) {
                    $validator->errors()->add('ids', 'Charges split together have to be from the same month.');
                }

                $flow = Flow::query()->with('children')->whereKey(array_column($this->input('lines'), 'flow_id'))->get()->first(fn (Flow $flow): bool => $flow->is_compound || $flow->is_escrow);

                if ($flow !== null) {
                    $validator->errors()->add('lines', "{$flow->name} is made up of its items: pick one of them.");
                }

                $cents = fn (iterable $amounts): int => (int) collect($amounts)->sum(fn (mixed $amount): int => (int) round((float) $amount * 100));

                if ($cents(array_column($this->input('lines'), 'amount')) !== $cents($charges->pluck('amount'))) {
                    $validator->errors()->add('lines', 'The parts have to add up to the whole charge.');
                }
            },
        ];
    }

    /** @return Collection<int, BankTransaction> */
    public function charges(): Collection
    {
        return BankTransaction::query()->whereKey((array) $this->input('ids'))->get();
    }

    /** @return list<array{flow_id: int, amount: float}> */
    public function lines(): array
    {
        return array_map(fn (array $line): array => ['flow_id' => (int) $line['flow_id'], 'amount' => round((float) $line['amount'], 2)], array_values($this->validated('lines')));
    }
}
