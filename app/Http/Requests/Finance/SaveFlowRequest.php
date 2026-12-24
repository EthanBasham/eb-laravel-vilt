<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use App\Models\Finance\Armada;
use App\Models\Finance\CardReward;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\SocialSecurityEarning;
use Carbon\Carbon;

/**
 * An income stream or an expense, created or edited.
 */
class SaveFlowRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $direction = $this->input('direction');

        return [
            'direction' => ['required', 'string', Rule::in(['income', 'expense'])],
            // The category list depends on the direction, so a salary cannot
            // be filed as an expense by posting the two fields mismatched.
            'category' => ['required', 'string', Rule::in(array_keys(config("finance.flow_categories.{$direction}") ?? []))],
            'name' => ['required', 'string', 'max:80'],
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999'],
            /*
             * An expense can be a percentage of one of the user's incomes
             * instead of an amount — a manager's fee on the rent. While it
             * is, the amount, frequency, rate and dates sent are ignored.
             */
            'percent_of_id' => [
                'nullable',
                'integer',
                'prohibited_if:direction,income',
                $this->owned(Flow::class)->where('direction', 'income'),
            ],
            'percent' => ['nullable', 'required_with:percent_of_id', 'required_if_accepted:follows_value', 'numeric', 'gt:0', 'max:100'],
            /*
             * Or a percentage of the asset it belongs to's value a year —
             * upkeep at 1% of a house's worth. `percent` is then that yearly
             * percentage, and it is paid monthly. Left out, as older callers
             * do, it stays as it was.
             */
            'follows_value' => ['sometimes', 'boolean', 'declined_if:direction,income', 'prohibits:percent_of_id'],
            'frequency' => ['required', 'string', Rule::in(array_keys(config('finance.frequencies')))],
            'hours_per_week' => ['nullable', 'required_if:frequency,hourly', 'numeric', 'between:0,168'],
            // When in its period it lands. Every key may be sent whatever the
            // frequency; only the frequency's own are kept (Flow::SCHEDULE_FIELDS).
            'schedule' => ['nullable', 'array'],
            'schedule.weekday' => ['nullable', 'integer', 'between:0,6'],
            'schedule.payday' => ['nullable', 'date'],
            'schedule.day' => ['nullable', 'integer', 'between:1,31'],
            'schedule.days' => ['nullable', 'array', 'max:2'],
            'schedule.days.*' => ['nullable', 'integer', 'between:1,31'],
            'schedule.months' => ['nullable', 'array', 'size:4'],
            'schedule.months.*' => ['required', 'integer', 'between:1,12'],
            'schedule.month' => ['nullable', 'integer', 'between:1,12'],
            'annual_growth_rate' => ['required', 'numeric', 'between:-50,50'],
            // Grow at the inflation in effect rather than the rate above,
            // which is kept for when this is turned off again. Left out, as
            // older callers do, it stays as it was.
            'is_inflation_adjusted' => ['sometimes', 'boolean'],
            // Null is an income that is not taxed. An expense has no treatment.
            'taxation' => ['nullable', 'prohibited_if:direction,expense', 'string', Rule::in(array_keys(config('finance.flow_taxations')))],
            // The share of the income that is taxed at all. Only read when
            // it has a treatment; an expense carries the default and ignores it.
            'taxed_portion' => ['required', 'numeric', 'between:0,100'],
            /*
             * What a bucket sets for every income in it: a category (any
             * income one that holds no items), how they are taxed (null is
             * not taxed) and the portion. No category leaves each income its
             * own. Read only on a bucket; left out, it stays as it was.
             */
            'item_category' => ['sometimes', 'nullable', 'string', Rule::in($this->itemCategories())],
            'item_taxation' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(config('finance.flow_taxations')))],
            'item_taxed_portion' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            // Whose Social Security record a wage or self-employment income
            // builds. Left out, as older callers do, it stays as it was.
            'earner' => ['sometimes', 'string', Rule::in(SocialSecurityEarning::PEOPLE)],
            'is_essential' => ['required', 'boolean'],
            // An expense that costs exactly what it is planned at, so the
            // budget records it each month. Left out, it stays as it was.
            'is_exact' => ['sometimes', 'boolean'],
            // A one-time income that came in without being counted on, left
            // out of what the glance pages plan. Left out, it stays as it was.
            'is_unplanned' => ['sometimes', 'boolean'],
            'starts_on' => ['nullable', 'date'],
            // A one-time amount added on Month at a Glance is recorded as
            // what its month actually came to. Not a column.
            'record_actual' => ['sometimes', 'boolean'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'holding_id' => ['nullable', 'integer', $this->owned(Holding::class)],
            'armada_id' => ['nullable', 'integer', $this->owned(Armada::class)],
            // The asset an income is paid into, or an expense out of.
            'account_id' => ['nullable', 'integer', $this->owned(Holding::class)->where('side', 'asset')],
            /*
             * The credit card an expense is charged to instead, and the
             * cashback it earns: one of the card's bonus categories, or a
             * rate of its own; neither is the card's base rate. A card and
             * an account are two answers to one question.
             */
            'card_id' => [
                'nullable',
                'integer',
                'prohibited_if:direction,income',
                'prohibits:account_id',
                $this->owned(Holding::class)->whereIn('type', $this->cardTypes()),
            ],
            'card_reward_id' => ['nullable', 'integer', $this->owned(CardReward::class)],
            'cashback_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            /*
             * The flow this one is an item of. It has to be the user's own
             * and stand at the top level itself — whereNull is what keeps
             * the nesting one deep. Whether it can hold items at all is
             * checked in after(), once both are known to exist.
             */
            'parent_id' => [
                'nullable',
                'integer',
                $this->owned(Flow::class)->whereNull('parent_id'),
                Rule::notIn([$this->route('flow')?->id]),
            ],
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
                if ($validator->errors()->hasAny(['direction', 'category', 'parent_id', 'account_id', 'card_id', 'card_reward_id'])) {
                    return;
                }

                $isItemized = fn (string $direction, string $category): bool => (bool) config("finance.flow_categories.{$direction}.{$category}.itemized", false);
                $editing = $this->route('flow');

                if ($this->filled('parent_id')) {
                    $parent = Flow::query()->find($this->input('parent_id'));

                    if (! $parent->is_itemized || $parent->direction !== $this->input('direction')) {
                        $validator->errors()->add('parent_id', "{$parent->name} cannot hold items.");
                    }

                    if ($isItemized($this->input('direction'), $this->input('category'))) {
                        $validator->errors()->add('category', 'An item cannot itself hold items. Pick an ordinary category.');
                    }

                    if ($parent->is_bucket && $this->input('frequency') !== 'once') {
                        $validator->errors()->add('frequency', "{$parent->name} holds one-time incomes only.");
                    }

                    // Moving a flow that holds items inside another would
                    // put its own items two levels down.
                    if ($editing?->children()->exists()) {
                        $validator->errors()->add('parent_id', 'A flow that holds items cannot be placed inside another.');
                    }
                }

                // A share of a value needs an asset of its own to have one.
                if ($this->boolean('follows_value') && ! $this->filled('parent_id') && ! Holding::query()->whereKey($this->input('holding_id'))->where('side', 'asset')->exists()) {
                    $validator->errors()->add('follows_value', 'Hang it off the property it is a share of.');
                }

                // Expenses that are a percentage of this income would be left
                // a percentage of an expense.
                if ($editing?->is_income && $this->input('direction') === 'expense' && $editing->shares()->exists()) {
                    $validator->errors()->add('direction', 'Other expenses are a percentage of this income. Change them first.');
                }

                // A paycheck is a W-2 wage's: its lines would be left on an
                // income that no longer has one.
                if ($editing?->paycheckLines()->exists() && ($this->input('direction') !== 'income' || $this->input('taxation') !== 'w2')) {
                    $validator->errors()->add('taxation', 'This income has paycheck deductions. Remove them before it stops being a W-2 wage.');
                }

                // One-time pay has only the taxes withheld from it.
                if ($this->input('frequency') === 'once' && $editing?->paycheckLines->contains(fn (PaycheckLine $line): bool => $line->section !== 'tax' || $line->basis !== 'per_paycheck')) {
                    $validator->errors()->add('frequency', 'One-time pay can only have taxes withheld, as plain amounts. Remove the other lines from its paycheck first.');
                }

                // Recategorising a flow out from under its items would leave
                // them inside something that cannot hold them.
                if ($editing && ! $isItemized($this->input('direction'), $this->input('category')) && $editing->children()->exists()) {
                    $validator->errors()->add('category', 'Move or remove the items inside this one before changing its category.');
                }

                $schedule = $this->input('schedule') ?? [];
                $frequency = $this->input('frequency');

                if (! is_array($schedule) || $validator->errors()->has('schedule*')) {
                    $schedule = [];
                }

                if ($frequency === 'semimonthly' && count(array_filter($schedule['days'] ?? [])) === 2 && count(array_unique(array_filter($schedule['days']))) === 1) {
                    $validator->errors()->add('schedule.days', 'Pick two different days.');
                }

                if ($frequency === 'quarterly' && count(array_unique($schedule['months'] ?? [])) < count($schedule['months'] ?? [])) {
                    $validator->errors()->add('schedule.months', 'Pick four different months.');
                }

                // February is given its 29th, for leap years.
                if ($frequency === 'annual' && isset($schedule['month'], $schedule['day']) && $schedule['day'] > Carbon::create(2024, (int) $schedule['month'])->daysInMonth) {
                    $validator->errors()->add('schedule.day', 'That month has no such day.');
                }

                // A bonus category is the card's own: an item with no card
                // or account of its own earns on the outer flow's.
                if ($this->filled('card_reward_id')) {
                    $cardId = $this->input('card_id') ?? ($this->filled('parent_id') && ! $this->filled('account_id') ? Flow::query()->find($this->input('parent_id'))?->card_id : null);

                    if ((int) CardReward::query()->whereKey($this->input('card_reward_id'))->value('holding_id') !== (int) $cardId) {
                        $validator->errors()->add('card_reward_id', 'Pick one of this card\'s categories.');
                    }
                }

                // Money lands in an account that carries a balance of its
                // own, not in one that is only the sum of others.
                if ($this->filled('account_id') && Holding::query()->where('parent_id', $this->input('account_id'))->exists()) {
                    $validator->errors()->add('account_id', 'Pick one of the accounts inside it.');
                }
            },
        ];
    }

    /**
     * The validated input as the columns to write. An item inside another
     * flow belongs to no holding and no armada of its own — it follows the
     * flow it sits in — and a flow hung off a holding follows the holding's
     * armada, so neither keeps one that would be ignored. A one-time flow
     * given no date is dated today: left undated it would land in whatever
     * year and month it is looked at in, every time.
     *
     * A percentage is kept only with the income it is a percentage of, or
     * for an expense following its asset's value.
     *
     * Only an expense can be exact. It is recorded from the month it was
     * first marked exact: an edit that keeps it exact keeps that month, and
     * marking it again starts afresh from this one.
     *
     * Only a one-time income can be unplanned; a bucket never is.
     *
     * @return array<string, mixed>
     */
    public function flowAttributes(): array
    {
        $validated = $this->safe()->except('record_actual');
        $parentId = $validated['parent_id'] ?? null;
        $holdingId = $parentId ? null : ($validated['holding_id'] ?? null);
        $editing = $this->route('flow');
        $isExact = $validated['direction'] === 'expense' && ($validated['is_exact'] ?? $editing?->is_exact ?? false);
        $followsValue = $validated['direction'] === 'expense' && $holdingId !== null && ! isset($validated['percent_of_id'])
            && ($validated['follows_value'] ?? $editing?->follows_value ?? false);
        $percent = $validated['percent'] ?? $editing?->percent;
        $followsValue = $followsValue && $percent !== null;

        // A bucket is a name over its items, with no amount or timing of its own.
        if ($validated['direction'] === 'income' && config("finance.flow_categories.income.{$validated['category']}.itemized", false)) {
            return [
                ...$validated,
                ...$this->itemTreatment($validated),
                'parent_id' => null,
                'holding_id' => null,
                'armada_id' => $validated['armada_id'] ?? null,
                'account_id' => $validated['account_id'] ?? null,
                'card_id' => null,
                'card_reward_id' => null,
                'cashback_rate' => null,
                'percent_of_id' => null,
                'percent' => null,
                'follows_value' => false,
                'amount' => 0,
                'frequency' => 'monthly',
                'hours_per_week' => null,
                'schedule' => null,
                'annual_growth_rate' => 0,
                'is_inflation_adjusted' => false,
                'taxation' => null,
                'earner' => 'self',
                'starts_on' => null,
                'ends_on' => null,
                'is_exact' => false,
                'exact_from' => null,
                'is_unplanned' => false,
            ];
        }

        // A bucket that sets its incomes' category and tax overrides what was sent.
        $validated = [
            ...$validated,
            ...($parentId ? Flow::query()->find($parentId)?->item_treatment ?? [] : []),
        ];

        return [
            ...$validated,
            'item_category' => null,
            'item_taxation' => null,
            'item_taxed_portion' => null,
            'parent_id' => $parentId,
            'holding_id' => $holdingId,
            'armada_id' => $parentId || $holdingId ? null : ($validated['armada_id'] ?? null),
            'account_id' => $validated['account_id'] ?? null,
            ...$this->cardAttributes($validated),
            'percent_of_id' => $validated['percent_of_id'] ?? null,
            'percent' => isset($validated['percent_of_id']) || $followsValue ? $percent : null,
            'follows_value' => $followsValue,
            // A share of a value is paid monthly; its amount today is kept
            // for when it stops following.
            ...($followsValue ? [
                'frequency' => 'monthly',
                'hours_per_week' => null,
                'is_inflation_adjusted' => false,
                'amount' => round((float) Holding::query()->with(['positions', 'children.positions'])->find($holdingId)?->value * $percent / 100 / 12, 2),
            ] : []),
            'schedule' => $this->schedule($validated['frequency'], $validated['schedule'] ?? []),
            'starts_on' => $validated['starts_on'] ?? ($validated['frequency'] === 'once' ? now()->toDateString() : null),
            'earner' => $this->earner($validated),
            'is_exact' => $isExact,
            'exact_from' => $isExact ? ($editing?->exact_from ?? now()->startOfMonth()->toDateString()) : null,
            'is_unplanned' => $validated['direction'] === 'income' && $validated['frequency'] === 'once'
                && ($validated['is_unplanned'] ?? $editing?->is_unplanned ?? false),
        ];
    }

    /**
     * What a bucket sets for every income in it. Left out, the bucket keeps
     * what it had; no category clears all three.
     *
     * @param  array<string, mixed>  $validated
     * @return array{item_category: string|null, item_taxation: string|null, item_taxed_portion: float|null}
     */
    private function itemTreatment(array $validated): array
    {
        $editing = $this->route('flow');
        $category = array_key_exists('item_category', $validated) ? $validated['item_category'] : $editing?->item_category;

        if ($category === null) {
            return ['item_category' => null, 'item_taxation' => null, 'item_taxed_portion' => null];
        }

        $taxation = array_key_exists('item_taxation', $validated) ? $validated['item_taxation'] : $editing?->item_taxation;

        return [
            'item_category' => $category,
            'item_taxation' => $taxation,
            'item_taxed_portion' => $taxation === null ? null : (float) ($validated['item_taxed_portion'] ?? $editing?->item_taxed_portion ?? 100),
        ];
    }

    /**
     * The categories a bucket can set for its incomes: any income category
     * that holds no items itself.
     *
     * @return list<string>
     */
    private function itemCategories(): array
    {
        return collect(config('finance.flow_categories.income'))->reject(fn (array $category): bool => $category['itemized'] ?? false)->keys()->all();
    }

    /**
     * Whose Social Security record it builds: only a W-2 wage or
     * self-employment income builds one, so anything else is the owner's.
     *
     * @param  array<string, mixed>  $validated
     */
    private function earner(array $validated): string
    {
        if ($validated['direction'] !== 'income' || ! in_array($validated['taxation'] ?? null, ['w2', 'self_employed'], true)) {
            return 'self';
        }

        return $validated['earner'] ?? $this->route('flow')?->earner ?? 'self';
    }

    /**
     * The card an expense is charged to and how its cashback is chosen. A
     * rate of its own wins over a category; an income, or an expense on no
     * card, keeps neither. An item with no card of its own is on the outer
     * flow's, unless it names an account to be paid from instead. A card's
     * own fee, charged to the card it belongs to, earns nothing.
     *
     * @param  array<string, mixed>  $validated
     * @return array{card_id: int|null, card_reward_id: int|null, cashback_rate: float|null}
     */
    private function cardAttributes(array $validated): array
    {
        $isExpense = $validated['direction'] === 'expense';
        $cardId = $isExpense ? ($validated['card_id'] ?? null) : null;
        $onACard = $cardId !== null || ($isExpense && isset($validated['parent_id']) && ! isset($validated['account_id']) && Flow::query()->whereKey($validated['parent_id'])->whereNotNull('card_id')->exists());
        $isOwnFee = $cardId !== null && ! isset($validated['parent_id']) && (int) ($validated['holding_id'] ?? 0) === (int) $cardId;
        $rate = $onACard ? ($validated['cashback_rate'] ?? null) : null;
        $rate = $isOwnFee ? 0.0 : $rate;

        return [
            'card_id' => $cardId,
            'card_reward_id' => $onACard && $rate === null ? ($validated['card_reward_id'] ?? null) : null,
            'cashback_rate' => $rate,
        ];
    }

    /**
     * The holding types expenses can be charged to.
     *
     * @return list<string>
     */
    private function cardTypes(): array
    {
        return collect(config('finance.holding_types'))->filter(fn (array $type): bool => $type['has_rewards'] ?? false)->keys()->all();
    }

    /**
     * The schedule as stored: only the keys the frequency takes, as whole
     * numbers, days and months in order — but a biweekly payday as a date,
     * which sets the weekday. A quarterly flow given no months
     * lands at the end of each quarter. Null when nothing is set.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, int|list<int>>|null
     */
    private function schedule(string $frequency, array $input): ?array
    {
        $schedule = [];

        foreach (Flow::SCHEDULE_FIELDS[$frequency] ?? [] as $key) {
            $value = $input[$key] ?? null;

            // A payday is a date, and its weekday is the flow's.
            if ($key === 'payday') {
                if ($value !== null) {
                    $schedule['payday'] = Carbon::parse($value)->toDateString();
                    $schedule['weekday'] = Carbon::parse($value)->dayOfWeek;
                }

                continue;
            }

            if (is_array($value)) {
                $value = array_map(intval(...), array_values(array_filter($value, is_numeric(...))));
                sort($value);
                $value = $value ?: null;
            } elseif ($value !== null) {
                $value = (int) $value;
            }

            if ($value !== null) {
                $schedule[$key] = $value;
            }
        }

        if ($frequency === 'quarterly' && ! isset($schedule['months'])) {
            $schedule['months'] = Flow::DEFAULT_QUARTER_MONTHS;
        }

        return $schedule ?: null;
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'hours_per_week.required_if' => 'An hourly rate needs the hours a week it is worked.',
        ];
    }
}
