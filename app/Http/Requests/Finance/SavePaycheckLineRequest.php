<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use App\Models\Finance\Holding;

/**
 * A line of a job's paycheck, added or changed.
 */
class SavePaycheckLineRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $type = config('finance.paycheck_line_types.'.$this->input('type'));

        return [
            'type' => ['required', 'string', Rule::in(array_keys(config('finance.paycheck_line_types')))],
            'name' => ['nullable', 'string', 'max:80'],
            // A percent of gross only where the type allows one.
            'basis' => ['required', 'string', Rule::in(($type['percent'] ?? false) ? ['per_paycheck', 'percent', 'annual'] : ['per_paycheck', 'annual'])],
            'amount' => ['required', 'numeric', 'min:0', $this->input('basis') === 'percent' ? 'max:100' : 'max:999999999'],
            // Only one of the user's own accounts, and only for a type that
            // is paid into one.
            'account_id' => ['nullable', 'integer', Rule::prohibitedIf(! isset($type['account'])), $this->owned(Holding::class)->where('side', 'asset')],
        ];
    }

    /**
     * The account has to be of a kind the type is paid into, and carry a
     * balance of its own.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['type', 'account_id']) || ! $this->filled('account_id')) {
                    return;
                }

                $type = config('finance.paycheck_line_types.'.$this->input('type'));
                $account = Holding::query()->with('parent')->find($this->input('account_id'));
                $taxType = $account->parent?->tax_type ?? $account->tax_type;

                if (! in_array($account->type, $type['account'], true) || (isset($type['account_tax']) && $taxType !== $type['account_tax'])) {
                    $validator->errors()->add('account_id', "A {$type['label']} line cannot be paid into {$account->name}.");
                }

                if ($account->children()->exists()) {
                    $validator->errors()->add('account_id', 'Pick one of the accounts inside it.');
                }
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function lineAttributes(): array
    {
        return [...$this->validated(), 'account_id' => $this->validated('account_id')];
    }
}
