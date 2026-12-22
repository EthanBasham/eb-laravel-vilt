<?php

namespace App\Http\Requests\Finance;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;

/**
 * A decision about some of the user's bank transactions: `approve` them as
 * guessed, or against `flow_id` (which moves them); mark them `transfer` or
 * `ignore` them; or `undo` a decision. A flow given is the user's own and
 * holds money of its own — not a household expense with items, nor an
 * escrow, nor money in the wrong direction.
 */
class ReviewTransactionsRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(['approve', 'transfer', 'ignore', 'undo'])],
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'distinct', $this->owned(BankTransaction::class)],
            'flow_id' => ['nullable', 'integer', Rule::prohibitedIf($this->input('action') !== 'approve'), $this->owned(Flow::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ids.*.exists' => 'A transaction on this page is no longer there. Reload the page and try again.',
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $flow = $validator->errors()->isEmpty() ? $this->flow() : null;

                if ($flow === null) {
                    return;
                }

                if ($flow->is_compound || $flow->is_escrow) {
                    $validator->errors()->add('flow_id', "{$flow->name} is made up of its items: pick one of them.");

                    return;
                }

                // A deposit goes against an income and a charge against an expense (a refund too).
                if ($flow->is_income && $this->transactions()->contains(fn (BankTransaction $transaction): bool => $transaction->is_spending)) {
                    $validator->errors()->add('flow_id', "Money going out can't be put against an income like {$flow->name}.");
                }
            },
        ];
    }

    /** @return Collection<int, BankTransaction> */
    public function transactions(): Collection
    {
        return BankTransaction::query()->whereKey((array) $this->input('ids'))->get();
    }

    public function flow(): ?Flow
    {
        $id = $this->input('flow_id');

        return $id === null ? null : Flow::query()->with('children')->find($id);
    }
}
