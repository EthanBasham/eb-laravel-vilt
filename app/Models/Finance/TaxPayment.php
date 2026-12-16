<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Database\Factories\Finance\TaxPaymentFactory;

/**
 * An estimated tax payment made by hand, for income no paycheck withholds
 * from. Counted on the Taxes page as paid toward its `tax_year`, beside
 * what the paychecks withhold.
 *
 * @property-read string $tax
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'tax_year', 'quarter', 'jurisdiction', 'paid_on', 'amount', 'notes'])]
class TaxPayment extends OwnedModel
{
    /** @use HasFactory<TaxPaymentFactory> */
    use HasFactory;

    protected $table = 'fin_tax_payments';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tax_year' => 'integer',
            'quarter' => 'integer',
            'paid_on' => 'date',
            'amount' => 'float',
        ];
    }

    /** The estimate it is set against: federal, or state & local. */
    protected function tax(): Attribute
    {
        return Attribute::get(fn (): string => config("finance.tax_payment_jurisdictions.{$this->jurisdiction}.tax", 'federal'));
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'tax_year' => $this->tax_year,
            'quarter' => $this->quarter,
            'jurisdiction' => $this->jurisdiction,
            'jurisdiction_label' => config("finance.tax_payment_jurisdictions.{$this->jurisdiction}.label", $this->jurisdiction),
            'paid_on' => $this->paid_on->toDateString(),
            'amount' => $this->amount,
            'notes' => $this->notes,
        ]);
    }

    // Scopes

    /** @param  Builder<TaxPayment>  $query */
    public function scopeOnlyForYear(Builder $query, int $year): void
    {
        $query->where('tax_year', $year);
    }

    /** @param  Builder<TaxPayment>  $query */
    public function scopeInDefaultOrder(Builder $query): void
    {
        $query->orderBy('paid_on')->orderBy('id');
    }
}
