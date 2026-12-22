<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Validator;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;

/**
 * Matches Plaid accounts to holdings, sent as a list of `{ id, holding_id }`
 * (null for none). Each is the user's own; a holding stands for one account
 * at most, here or among those not sent; and it has to take a balance of
 * its own, not be valued by the accounts or positions inside it.
 */
class MatchPlaidAccountsRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'accounts' => ['required', 'array', 'max:200'],
            'accounts.*.id' => ['required', 'integer', 'distinct', $this->owned(PlaidAccount::class)],
            'accounts.*.holding_id' => ['nullable', 'integer', 'distinct', $this->owned(Holding::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'accounts.*.holding_id.distinct' => 'An account in the fleet can stand for one bank account only.',
            'accounts.*.id.exists' => 'A bank account on this page is no longer connected. Reload the page and match again.',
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

                $matches = $this->matches();
                $holdingIds = array_values(array_filter($matches));

                $valuedByContents = Holding::query()->whereKey($holdingIds)
                    ->where(fn ($query) => $query->has('children')->orHas('positions'))
                    ->pluck('name');

                if ($valuedByContents->isNotEmpty()) {
                    $validator->errors()->add('accounts', 'These are valued by what is inside them, not a balance of their own: '.$valuedByContents->join(', ').'.');
                }

                $takenElsewhere = PlaidAccount::query()->onlyOwnedBy($this->user())
                    ->whereKeyNot(array_keys($matches))->whereIn('holding_id', $holdingIds)
                    ->with('holding')->get()->map(fn (PlaidAccount $account): string => $account->holding->name);

                if ($takenElsewhere->isNotEmpty()) {
                    $validator->errors()->add('accounts', 'Already matched to another bank account: '.$takenElsewhere->join(', ').'.');
                }
            },
        ];
    }

    /**
     * The matches, holding id (or null) by Plaid account id.
     *
     * @return array<int, int|null>
     */
    public function matches(): array
    {
        return collect($this->validated('accounts'))
            ->mapWithKeys(fn (array $row): array => [(int) $row['id'] => isset($row['holding_id']) ? (int) $row['holding_id'] : null])
            ->all();
    }
}
