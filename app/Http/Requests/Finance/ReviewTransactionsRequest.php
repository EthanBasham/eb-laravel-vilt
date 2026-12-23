<?php

namespace App\Http\Requests\Finance;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;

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
            // What some of them were picked to be for instead of their guess, by id.
            'picks' => ['nullable', 'array:'.implode(',', array_filter((array) $this->input('ids'), 'is_scalar')), Rule::prohibitedIf($this->input('action') !== 'approve' || $this->filled('flow_id'))],
            'picks.*' => ['integer', $this->owned(Flow::class)],
            // The other end of transfers: null is somewhere not tracked, and leaving it out has it worked out.
            'holding_id' => ['nullable', 'integer', Rule::prohibitedIf($this->input('action') !== 'transfer'), $this->owned(Holding::class)],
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
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $transactions = $this->transactions();

                if ($this->filled('holding_id') && $transactions->load('account')->contains(fn (BankTransaction $transaction): bool => $transaction->account->holding_id === $this->integer('holding_id'))) {
                    $validator->errors()->add('holding_id', 'A transfer goes between two accounts: pick the other one.');
                }

                foreach ($this->flows() as $flow) {
                    $this->validateFlow($validator, $flow, $this->filled('flow_id') ? $transactions : $transactions->whereIn('id', array_keys($this->picks(), $flow->id)));
                }
            },
        ];
    }

    /**
     * Whether transactions can go against a flow.
     *
     * @param  Collection<int, BankTransaction>  $transactions
     */
    private function validateFlow(Validator $validator, Flow $flow, Collection $transactions): void
    {
        if ($flow->is_compound || $flow->is_escrow) {
            $validator->errors()->add('flow_id', "{$flow->name} is made up of its items: pick one of them.");

            return;
        }

        // A deposit goes against an income and a charge against an expense (a refund too).
        if ($flow->is_income && $transactions->contains(fn (BankTransaction $transaction): bool => $transaction->is_spending)) {
            $validator->errors()->add('flow_id', "Money going out can't be put against an income like {$flow->name}.");
        }
    }

    /**
     * What was picked for each transaction in place of its guess, by its id.
     *
     * @return array<int, int>
     */
    public function picks(): array
    {
        return array_map(intval(...), (array) $this->input('picks'));
    }

    /**
     * Every flow named, whether for them all or picked for some.
     *
     * @return Collection<int, Flow>
     */
    public function flows(): Collection
    {
        return Flow::query()->with('children')->whereKey(array_unique([...array_filter([$this->input('flow_id')]), ...$this->picks()]))->get();
    }

    /** @return Collection<int, BankTransaction> */
    public function transactions(): Collection
    {
        return BankTransaction::query()->whereKey((array) $this->input('ids'))->get();
    }

    /** The other end the user gave for transfers, if they did. */
    public function counterHolding(): ?Holding
    {
        return $this->filled('holding_id') ? Holding::query()->find($this->input('holding_id')) : null;
    }

    public function flow(): ?Flow
    {
        $id = $this->input('flow_id');

        return $id === null ? null : Flow::query()->with('children')->find($id);
    }
}
