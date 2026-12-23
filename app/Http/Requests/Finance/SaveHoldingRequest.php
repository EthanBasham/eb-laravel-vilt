<?php

namespace App\Http\Requests\Finance;

use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use App\Models\Finance\Armada;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Holding;

/**
 * An asset or a liability, created or edited.
 *
 * `side` is not accepted: it follows from the type, and holdingAttributes()
 * sets it from config so the two can never disagree. `armada_id` is cleared
 * on an account inside another, which follows the outer account's.
 *
 * A holding in a flotilla takes the flotilla's armada, and a loan in one is
 * secured by the flotilla's asset, whatever was sent. Left out, as the
 * ordinary holding form does, `flotilla_id` stays as it was.
 */
class SaveHoldingRequest extends FinanceRequest
{
    /** What is a loan record's, not the holding's. */
    private const LOAN_TERMS = ['closed_on', 'first_payment_on', 'amount', 'term_months'];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $type = $this->input('type');
        $isAsset = is_string($type) && config("finance.holding_types.{$type}.side") === 'asset';
        $buildsName = is_string($type) && config("finance.holding_types.{$type}.builds_name", false);

        return [
            'type' => ['required', 'string', Rule::in(array_keys(config('finance.holding_types')))],
            // The two facts about a retirement account. Required for one, and
            // discarded for anything else — see holdingAttributes().
            'plan_type' => ['nullable', 'required_if:type,retirement', 'string', Rule::in(array_keys(config('finance.retirement_plans')))],
            'tax_type' => ['nullable', 'required_if:type,retirement', 'string', Rule::in(array_keys(config('finance.retirement_tax_types')))],
            // Optional where the type can build one from its facts.
            'name' => [Rule::requiredIf(! $buildsName), 'nullable', 'string', 'max:80'],
            'institution' => ['nullable', 'string', 'max:80'],
            'balance' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            // How much of a Roth account was paid in rather than earned, kept
            // only on one. Left out, it stays as it was.
            'contributed' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            // Kept only on a type that has one — see holdingAttributes().
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            // A credit card's rewards and statements, kept only on a type
            // with rewards. Left out, as older callers do, each stays as it was.
            'cashback_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'statement_day' => ['sometimes', 'nullable', 'integer', 'between:1,31'],
            // Autopay clears each statement in full from the payment account.
            'pays_in_full' => ['sometimes', 'boolean'],
            // Where its cashback is paid; none is a statement credit.
            'rewards_account_id' => ['sometimes', 'nullable', 'integer', $this->owned(Holding::class)->where('side', 'asset')],
            // Likewise only kept on a type that offers the choice.
            'is_liquid' => ['sometimes', 'boolean'],
            // Required for an asset. A debt may leave either blank, which is
            // saved as 0 — an interest-free loan, a deferred payment.
            'annual_rate' => [Rule::requiredIf($isAsset), 'nullable', 'numeric', 'between:-100,100'],
            // Grow at the market return instead of the rate above, which is
            // kept for when this is turned off. Only on a type that offers
            // it; left out, as older callers do, it stays as it was.
            'follows_market' => ['sometimes', 'boolean'],
            'monthly_contribution' => [Rule::requiredIf($isAsset), 'nullable', 'numeric', 'min:0', 'max:999999999'],
            // Paid with a mortgage on top of the payment above, which is its
            // principal and interest. A change starts in `escrow_from`, or
            // this month; left out, the escrow stays as it was.
            'escrow' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'escrow_from' => ['nullable', 'date_format:Y-m'],
            // The day a debt's payment is due; kept only on a debt.
            'payment_day' => ['nullable', 'integer', 'between:1,31'],
            // The account a debt is paid from, if its payment should leave
            // one. Left out, it stays as it was.
            'payment_account_id' => ['sometimes', 'nullable', 'integer', $this->owned(Holding::class)->where('side', 'asset')],
            // Its latest loan record's, with the rate and payment above;
            // kept only for a type that has records, and left out, as they were.
            ...$this->loanRules(),
            /*
             * Only one of the user's own assets can stand behind a debt.
             * Without the user_id constraint this would accept any id in the
             * table, and the holding page would then print someone else's
             * property name beside the loan.
             */
            'secured_by_id' => [
                'nullable',
                'integer',
                $this->owned(Holding::class)->where('side', 'asset'),
                Rule::notIn([$this->route('holding')?->id]),
            ],
            /*
             * The account this one sits inside. It has to be the user's own,
             * and has to stand at the top level itself — whereNull is what
             * keeps the nesting one deep. Whether the parent's type may hold
             * this type is checked in after(), once both are known to exist.
             */
            'parent_id' => [
                'nullable',
                'integer',
                $this->owned(Holding::class)->whereNull('parent_id'),
                Rule::notIn([$this->route('holding')?->id]),
            ],
            'armada_id' => ['nullable', 'integer', $this->owned(Armada::class)],
            'flotilla_id' => ['sometimes', 'nullable', 'integer', $this->owned(Flotilla::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * The rules that need two fields, or the row being edited, to judge.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['type', 'parent_id', 'flotilla_id'])) {
                    return;
                }

                if ($flotilla = $this->flotilla()) {
                    $kind = config("finance.flotilla_kinds.{$flotilla->kind}");
                    $isAsset = config("finance.holding_types.{$this->input('type')}.side") === 'asset';

                    if (! in_array($this->input('type'), $isAsset ? $kind['asset_types'] : $kind['loan_types'], true)) {
                        $validator->errors()->add('type', "{$flotilla->name} cannot hold this type.");
                    }

                    if ($isAsset && $flotilla->holdings()->onlyAssets()->whereKeyNot($this->route('holding')?->id)->exists()) {
                        $validator->errors()->add('flotilla_id', "{$flotilla->name} already has its asset.");
                    }

                    if ($this->filled('parent_id')) {
                        $validator->errors()->add('parent_id', 'A holding in a flotilla cannot sit inside another.');
                    }
                }

                $type = $this->input('type');
                $editing = $this->route('holding');

                // Money leaves an account that carries a balance of its own,
                // not one that is only the sum of others.
                if ($this->filled('payment_account_id') && ! $validator->errors()->has('payment_account_id') && Holding::query()->where('parent_id', $this->input('payment_account_id'))->exists()) {
                    $validator->errors()->add('payment_account_id', 'Pick one of the accounts inside it.');
                }

                if ($this->filled('rewards_account_id') && ! $validator->errors()->has('rewards_account_id') && Holding::query()->where('parent_id', $this->input('rewards_account_id'))->exists()) {
                    $validator->errors()->add('rewards_account_id', 'Pick one of the accounts inside it.');
                }

                // Autopay pays from somewhere: the account sent, or with none
                // sent, the one it is paid from already.
                $payingFrom = $this->has('payment_account_id') ? $this->input('payment_account_id') : $editing?->payment_account_id;

                if (config("finance.holding_types.{$type}.has_rewards", false) && $this->boolean('pays_in_full') && ! $payingFrom) {
                    $validator->errors()->add('payment_account_id', 'Autopay needs an account to pay the statement from.');
                }

                // Only a loan borrowed once has records, and a card would lose them.
                if ($editing?->currentLoan()?->previous() && ! config("finance.holding_types.{$type}.has_loan_records")) {
                    $validator->errors()->add('type', 'Remove this loan\'s refinances before changing it to this type.');
                } elseif ($record = $editing?->currentLoan()) {
                    foreach ($record->previous() ? ['closed_on', 'first_payment_on', 'amount'] : [] as $field) {
                        if ($this->has($field) && ! $this->filled($field)) {
                            $validator->errors()->add($field, 'A refinance needs this.');
                        }
                    }

                    if (! $validator->errors()->has('closed_on')) {
                        $this->validateClosing($validator, $editing, $record);
                    }
                }

                if ($this->filled('parent_id')) {
                    $parent = Holding::query()->find($this->input('parent_id'));
                    $holds = (array) config("finance.holding_types.{$parent->type}.holds", []);

                    if (! in_array($type, $holds, true)) {
                        $validator->errors()->add('parent_id', "A {$parent->type_label} cannot hold this type of account.");
                    }

                    // Moving a compound account inside another would put its
                    // own children two levels down.
                    if ($editing?->children()->exists()) {
                        $validator->errors()->add('parent_id', 'An account that holds other accounts cannot be placed inside one.');
                    }
                }

                // Changing a compound account's type out from under the
                // accounts inside it would leave them in something that
                // cannot hold them.
                if ($editing && config("finance.holding_types.{$type}.holds") === null && $editing->children()->exists()) {
                    $validator->errors()->add('type', 'Move or remove the accounts inside this one before changing its type.');
                }
            },
        ];
    }

    /**
     * A credit card's rewards and statement settings, as saved: each left
     * out stays as it was, and every one is cleared on a type without
     * rewards. On autopay the monthly payment is nothing — each statement
     * is paid whole, and what it pays for is already counted as the charged
     * expenses.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function cardAttributes(array $validated, ?Holding $editing): array
    {
        if (! config("finance.holding_types.{$validated['type']}.has_rewards", false)) {
            return ['cashback_rate' => null, 'statement_day' => null, 'pays_in_full' => false, 'rewards_account_id' => null];
        }

        $kept = fn (string $key, mixed $default = null): mixed => array_key_exists($key, $validated) ? $validated[$key] : ($editing?->{$key} ?? $default);
        $paysInFull = (bool) $kept('pays_in_full', false);

        return [
            'cashback_rate' => $kept('cashback_rate'),
            'statement_day' => $kept('statement_day'),
            'pays_in_full' => $paysInFull,
            'rewards_account_id' => $kept('rewards_account_id'),
            ...($paysInFull ? ['monthly_contribution' => 0] : []),
        ];
    }

    /**
     * The flotilla the holding is in once saved: the one sent, or with none
     * sent, the one it is already in.
     */
    public function flotilla(): ?Flotilla
    {
        $id = $this->has('flotilla_id') ? $this->input('flotilla_id') : $this->route('holding')?->flotilla_id;

        return $id ? Flotilla::query()->whereKey($id)->where('user_id', $this->user()->id)->first() : null;
    }

    /**
     * The loan terms sent, for its latest record.
     *
     * @return array<string, mixed>
     */
    public function loanTerms(): array
    {
        return Arr::only($this->validated(), self::LOAN_TERMS);
    }

    /** The escrow sent, or null to leave it as it is. */
    public function escrow(): ?float
    {
        $escrow = $this->validated('escrow');

        return $escrow === null ? null : (float) $escrow;
    }

    /**
     * The validated input as the columns to write: `side` filled in from the
     * type, and the retirement facts cleared on anything that is not a
     * retirement account, so a holding changed from one to another type does
     * not keep describing itself as a Roth IRA. A credit limit is cleared the
     * same way on a type that has none, as is the liquid choice, and a
     * payment day on anything not a debt. A debt's blank rate or payment
     * is saved as 0.
     *
     * @return array<string, mixed>
     */
    public function holdingAttributes(): array
    {
        // Neither is a column: Holding::saveDetails() puts them where they go.
        $validated = Arr::except($this->validated(), ['escrow', 'escrow_from', ...self::LOAN_TERMS]);
        $isRetirement = $validated['type'] === 'retirement';
        $flotilla = $this->flotilla();
        $editing = $this->route('holding');

        // An account paid into by payroll keeps the contribution its lines
        // set, whatever the form sent.
        if ($editing?->paycheckLines()->exists()) {
            $validated['monthly_contribution'] = $editing->monthly_contribution;
        }

        if ($flotilla) {
            $isAsset = config("finance.holding_types.{$validated['type']}.side") === 'asset';
            $validated = [
                ...$validated,
                'flotilla_id' => $flotilla->id,
                'armada_id' => $flotilla->armada_id,
                'secured_by_id' => $isAsset ? null : $flotilla->holdings()->onlyAssets()->value('id'),
            ];
        }

        return [
            ...$validated,
            'side' => config("finance.holding_types.{$validated['type']}.side"),
            'plan_type' => $isRetirement ? $validated['plan_type'] : null,
            'tax_type' => $isRetirement ? $validated['tax_type'] : null,
            // On the account itself, never on one inside it.
            'contributed' => $isRetirement && $validated['tax_type'] === 'roth' && ($validated['parent_id'] ?? null) === null
                ? (array_key_exists('contributed', $validated) ? $validated['contributed'] : $editing?->contributed)
                : null,
            'annual_rate' => $validated['annual_rate'] ?? 0,
            'monthly_contribution' => $validated['monthly_contribution'] ?? 0,
            'payment_day' => config("finance.holding_types.{$validated['type']}.side") === 'liability' ? ($validated['payment_day'] ?? null) : null,
            'payment_account_id' => config("finance.holding_types.{$validated['type']}.side") === 'liability' ? (array_key_exists('payment_account_id', $validated) ? $validated['payment_account_id'] : $editing?->payment_account_id) : null,
            'is_liquid' => config("finance.holding_types.{$validated['type']}.has_liquidity_choice", false) && ($validated['is_liquid'] ?? false),
            'follows_market' => config("finance.holding_types.{$validated['type']}.follows_market", false) && ($validated['follows_market'] ?? $this->route('holding')?->follows_market ?? false),
            'credit_limit' => config("finance.holding_types.{$validated['type']}.has_credit_limit", false) ? ($validated['credit_limit'] ?? null) : null,
            ...$this->cardAttributes($validated, $editing),
            'parent_id' => $validated['parent_id'] ?? null,
            // An account inside another sails with the outer one.
            'armada_id' => ($validated['parent_id'] ?? null) ? null : ($validated['armada_id'] ?? null),
        ];
    }
}
