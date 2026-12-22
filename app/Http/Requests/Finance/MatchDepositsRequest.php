<?php

namespace App\Http\Requests\Finance;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Validator;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;

/**
 * Deposits to confirm together against the incomes they paid between them.
 * The deposits are the user's own, posted and still up for review; the
 * incomes are the user's own and hold money of their own (not a bucket).
 */
class MatchDepositsRequest extends FinanceRequest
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
            'flow_ids' => ['required', 'array', 'min:1', 'max:50'],
            'flow_ids.*' => ['integer', 'distinct', $this->owned(Flow::class)->where('direction', 'income')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ids.*.exists' => 'A deposit on this page is no longer there. Reload the page and try again.',
            'flow_ids.required' => 'Pick the incomes these deposits paid.',
            'flow_ids.*.exists' => 'Deposits can only be matched to your incomes.',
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

                if (! $this->deposits()->every->is_open_deposit) {
                    $validator->errors()->add('ids', 'Only posted deposits still up for review can be matched.');
                }

                $bucket = $this->incomes()->first(fn (Flow $flow): bool => $flow->is_compound);

                if ($bucket !== null) {
                    $validator->errors()->add('flow_ids', "{$bucket->name} is made up of its items: pick one of them.");
                }
            },
        ];
    }

    /** @return Collection<int, BankTransaction> */
    public function deposits(): Collection
    {
        return BankTransaction::query()->whereKey((array) $this->input('ids'))->get();
    }

    /** @return Collection<int, Flow> */
    public function incomes(): Collection
    {
        return Flow::query()->with('children')->whereKey((array) $this->input('flow_ids'))->get();
    }
}
