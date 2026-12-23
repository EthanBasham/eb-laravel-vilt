<?php

namespace App\Http\Requests\Finance;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;

/**
 * What the user decided each of several transactions to be, approved in one
 * go: against a `flow` (an income for money in, an expense for money out), a
 * `refund` taken off an expense, `split` between expenses, a `transfer`, an
 * estimated `tax_payment`, or to `ignore`. All are the user's own and still
 * up for review.
 */
class DecideTransactionsRequest extends FinanceRequest
{
    public const KINDS = ['flow', 'refund', 'split', 'transfer', 'tax_payment', 'ignore'];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'decisions' => ['required', 'array', 'list', 'min:1', 'max:500'],
            'decisions.*.id' => ['required', 'integer', 'distinct', $this->owned(BankTransaction::class)],
            'decisions.*.as' => ['required', Rule::in(self::KINDS)],
            'decisions.*.flow_id' => ['nullable', 'required_if:decisions.*.as,flow,refund', 'integer', $this->owned(Flow::class)],
            // A transfer's other end: null is somewhere not tracked, and leaving it out has it worked out.
            'decisions.*.holding_id' => ['nullable', 'integer', $this->owned(Holding::class)],
            'decisions.*.lines' => ['nullable', 'required_if:decisions.*.as,split', 'array', 'list', 'min:2', 'max:20'],
            'decisions.*.lines.*.flow_id' => ['required', 'integer', $this->owned(Flow::class)->where('direction', 'expense')],
            'decisions.*.lines.*.amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999'],
            // An estimated tax payment: who it went to, and what it was for.
            'decisions.*.jurisdiction' => ['nullable', 'required_if:decisions.*.as,tax_payment', 'string', Rule::in(array_keys(config('finance.tax_payment_jurisdictions')))],
            'decisions.*.tax_year' => ['nullable', 'required_if:decisions.*.as,tax_payment', 'integer', 'between:2000,2100'],
            'decisions.*.quarter' => ['nullable', 'integer', Rule::in(array_keys(config('finance.estimated_tax_due')))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'decisions.*.id.exists' => 'A transaction on this page is no longer there. Reload the page and try again.',
            'decisions.*.flow_id.*' => 'Pick one of your incomes or expenses for every transaction.',
            'decisions.*.jurisdiction.*' => 'Pick who the tax was paid to.',
            'decisions.*.tax_year.*' => 'Pick the year the tax was for.',
            'decisions.*.lines.*' => 'Split it between at least two expenses.',
            'decisions.*.lines.*.flow_id.*' => 'A charge can only be split between your expenses.',
            'decisions.*.lines.*.amount.*' => 'Every part needs an amount above zero, in dollars and cents.',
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

                $decisions = collect($this->input('decisions'));
                $transactions = BankTransaction::query()->with('account')->whereKey($decisions->pluck('id'))->get()->keyBy('id');
                $flows = Flow::query()->with('children')->whereKey($decisions->pluck('flow_id')->merge($decisions->pluck('lines')->flatten(1)->pluck('flow_id'))->filter()->unique())->get()->keyBy('id');

                foreach ($decisions as $index => $decision) {
                    $error = $this->errorIn($decision, $transactions[$decision['id']], $flows);

                    if ($error !== null) {
                        $validator->errors()->add("decisions.{$index}", $error);
                    }
                }
            },
        ];
    }

    /**
     * What is wrong with a decision, if anything.
     *
     * @param  array<string, mixed>  $decision
     * @param  Collection<int, Flow>  $flows
     */
    private function errorIn(array $decision, BankTransaction $transaction, Collection $flows): ?string
    {
        $merchant = $transaction->merchant;
        $lines = $decision['as'] === 'split' ? collect($decision['lines']) : collect();
        $flow = in_array($decision['as'], ['flow', 'refund'], true) ? $flows[$decision['flow_id']] : null;
        $madeUp = $lines->map(fn (array $line): Flow => $flows[$line['flow_id']])->push($flow)->filter()->first(fn (Flow $flow): bool => $flow->is_compound || $flow->is_escrow);
        $cents = fn (mixed $amount): int => (int) round((float) $amount * 100);

        return match (true) {
            $transaction->status !== 'unreviewed' || $transaction->removed_at !== null => "{$merchant} is no longer up for review. Reload the page and try again.",
            $madeUp !== null => "{$madeUp->name} is made up of its items: pick one of them.",
            $decision['as'] === 'flow' && $flow->is_income === $transaction->is_spending => $transaction->is_spending ? "Money going out can't be put against an income like {$flow->name}." : "{$merchant} is money in: pick an income, or make it a refund.",
            $decision['as'] === 'refund' && ($transaction->is_spending || $flow->is_income) => 'A refund is money in, taken off an expense.',
            $decision['as'] === 'split' && ! $transaction->is_open_charge => 'Only posted charges can be split.',
            $lines->pluck('flow_id')->duplicates()->isNotEmpty() => 'Each expense can only be one part of a split.',
            $lines->isNotEmpty() && $lines->sum(fn (array $line): int => $cents($line['amount'])) !== $cents($transaction->amount) => "The parts of {$merchant} have to add up to the whole charge.",
            $decision['as'] === 'transfer' && isset($decision['holding_id']) && (int) $decision['holding_id'] === $transaction->account->holding_id => 'A transfer goes between two accounts: pick the other one.',
            $decision['as'] === 'tax_payment' && ! $transaction->is_open_charge => 'Only a posted charge can be a tax payment.',
            default => null,
        };
    }

    /**
     * @return list<array{id: int, as: string, flow_id?: int|null, holding_id?: int|null, lines?: list<array{flow_id: int, amount: float}>|null, jurisdiction?: string|null, tax_year?: int|null, quarter?: int|null}>
     */
    public function decisions(): array
    {
        return $this->validated('decisions');
    }
}
