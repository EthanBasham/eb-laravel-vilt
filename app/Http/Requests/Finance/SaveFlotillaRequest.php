<?php

namespace App\Http\Requests\Finance;

use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use App\Models\Finance\Armada;

/**
 * A flotilla, launched or edited.
 *
 * Launching one takes its asset too, and a loan against it if there is one:
 * the three are made together (Flotilla::launch()). An edit is only the
 * flotilla's own name, armada and notes — its holdings are edited as
 * holdings, from its page.
 */
class SaveFlotillaRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $launching = $this->route('flotilla') === null;
        $kind = config('finance.flotilla_kinds.'.$this->kind());

        return [
            'kind' => ['sometimes', 'string', Rule::in(array_keys(config('finance.flotilla_kinds')))],
            'name' => ['required', 'string', 'max:80'],
            'armada_id' => ['nullable', 'integer', $this->owned(Armada::class)],
            'notes' => ['nullable', 'string', 'max:2000'],

            'asset' => [Rule::requiredIf($launching), Rule::prohibitedIf(! $launching), 'array'],
            'asset.type' => ['sometimes', 'string', Rule::in($kind['asset_types'] ?? [])],
            'asset.balance' => ['required_with:asset', 'numeric', 'min:0', 'max:999999999999'],
            'asset.annual_rate' => ['required_with:asset', 'numeric', 'between:-100,100'],
            'asset.monthly_contribution' => ['nullable', 'numeric', 'min:0', 'max:999999999'],

            // Optional: a house owned outright has none.
            'loan' => ['nullable', Rule::prohibitedIf(! $launching), 'array'],
            'loan.type' => ['required_with:loan', 'string', Rule::in($kind['loan_types'] ?? [])],
            'loan.balance' => ['required_with:loan', 'numeric', 'min:0', 'max:999999999999'],
            'loan.annual_rate' => ['nullable', 'numeric', 'between:-100,100'],
            'loan.monthly_contribution' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'loan.escrow' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'loan.credit_limit' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            ...$this->loanRules('loan.'),
        ];
    }

    /** The kind sent, or the one being edited, or the first there is. */
    public function kind(): string
    {
        $kind = $this->route('flotilla')?->kind ?? $this->input('kind');

        return is_string($kind) && config("finance.flotilla_kinds.{$kind}") ? $kind : array_key_first(config('finance.flotilla_kinds'));
    }

    /**
     * The flotilla's own columns.
     *
     * @return array<string, mixed>
     */
    public function flotillaAttributes(): array
    {
        $attributes = [
            'name' => $this->validated('name'),
            'armada_id' => $this->validated('armada_id'),
            'notes' => $this->validated('notes'),
        ];

        if ($this->route('flotilla') === null) {
            $attributes['kind'] = $this->kind();
        }

        return $attributes;
    }

    /**
     * The asset's columns, its type the kind's first when none is sent.
     *
     * @return array<string, mixed>
     */
    public function assetAttributes(): array
    {
        $asset = $this->validated('asset');
        $type = $asset['type'] ?? config("finance.flotilla_kinds.{$this->kind()}.asset_types")[0];

        return [
            'type' => $type,
            'balance' => $asset['balance'],
            'annual_rate' => $asset['annual_rate'],
            'monthly_contribution' => $asset['monthly_contribution'] ?? 0,
        ];
    }

    /**
     * The loan's columns, with its escrow and its record's terms, or null with none. A blank rate or payment is 0,
     * as for any debt; a limit is kept only on a type that has one.
     *
     * @return array<string, mixed>|null
     */
    public function loanAttributes(): ?array
    {
        $loan = $this->validated('loan');

        if (! $loan) {
            return null;
        }

        return [
            'type' => $loan['type'],
            'balance' => $loan['balance'],
            'annual_rate' => $loan['annual_rate'] ?? 0,
            'monthly_contribution' => $loan['monthly_contribution'] ?? 0,
            'escrow' => isset($loan['escrow']) ? (float) $loan['escrow'] : null,
            'terms' => Arr::only($loan, ['closed_on', 'first_payment_on', 'amount', 'term_months']),
            'credit_limit' => config("finance.holding_types.{$loan['type']}.has_credit_limit", false) ? ($loan['credit_limit'] ?? null) : null,
        ];
    }
}
