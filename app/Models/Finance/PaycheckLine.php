<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Database\Factories\Finance\PaycheckLineFactory;

/**
 * One line of a job's paycheck beyond its gross: a deduction taken from it,
 * a tax withheld from it, or a benefit the employer pays on top. What kind
 * is its `type`, a key of config finance.paycheck_line_types.
 *
 * `amount` is read by `basis`: per paycheck, a percent of the gross, or a
 * year. Its figures follow the income it belongs to, so load `flow` before
 * reading them across a list.
 *
 * One-time pay (a bonus) has tax lines only, each a plain amount per
 * paycheck, that being its one paycheck. Like the pay itself they come to
 * nothing a year or a month, so read `per_paycheck` for those.
 *
 * A line that names an account (a 401(k), an HSA) sets that account's
 * monthly contribution: every change goes through saveFor(), revise() or
 * remove(), which bring the accounts it touches back in step.
 *
 * @property-read string $section
 * @property-read string $label
 * @property-read float $annual_amount
 * @property-read float $per_paycheck
 * @property-read float $current_monthly_amount
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'flow_id', 'account_id', 'type', 'name', 'basis', 'amount'])]
class PaycheckLine extends OwnedModel
{
    /** @use HasFactory<PaycheckLineFactory> */
    use HasFactory;

    protected $table = 'fin_paycheck_lines';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'float',
        ];
    }

    /**
     * Adds a line to a job's paycheck.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function saveFor(Flow $flow, array $attributes): self
    {
        return DB::transaction(function () use ($flow, $attributes): self {
            $line = static::query()->create([...$attributes, 'user_id' => $flow->user_id, 'flow_id' => $flow->id]);
            $line->syncAccounts();

            return $line;
        });
    }

    /**
     * Changes the line, and the contribution of the account it was paid into
     * as well as the one it is paid into now.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function revise(array $attributes): void
    {
        DB::transaction(function () use ($attributes): void {
            $was = $this->account_id;

            $this->update($attributes);
            $this->syncAccounts($was);
        });
    }

    /** Removes the line, and its part of an account's contribution. */
    public function remove(): void
    {
        DB::transaction(function (): void {
            $this->delete();
            $this->syncAccounts();
        });
    }

    /**
     * Brings the account the line is paid into — and `$also`, one it was
     * paid into before — back in step with the lines that name it.
     */
    public function syncAccounts(?int $also = null): void
    {
        Holding::query()->whereKey(array_filter([$this->account_id, $also]))->get()->each->syncPayrollContribution();
    }

    protected function section(): Attribute
    {
        return Attribute::get(fn (): string => config("finance.paycheck_line_types.{$this->type}.section", 'deduction'));
    }

    /** Its own name, or its type's. */
    protected function label(): Attribute
    {
        return Attribute::get(fn (): string => $this->name ?: config("finance.paycheck_line_types.{$this->type}.label", $this->type));
    }

    /**
     * What it comes to over a year of the job at its run rate: a percent of
     * the gross, a paycheck's amount times the paychecks in a year, or the
     * year's amount as it stands.
     */
    protected function annualAmount(): Attribute
    {
        return Attribute::get(fn (): float => match ($this->basis) {
            'percent' => $this->flow->annual_amount * $this->amount / 100,
            'annual' => $this->amount,
            default => $this->amount * $this->flow->paychecks_a_year,
        });
    }

    protected function perPaycheck(): Attribute
    {
        return Attribute::get(fn (): float => $this->flow->paychecks_a_year > 0 ? $this->annual_amount / $this->flow->paychecks_a_year : $this->amount);
    }

    /**
     * What it comes to a month today: nothing while the job has not started
     * or has ended, as the job's own current_monthly_amount.
     */
    protected function currentMonthlyAmount(): Attribute
    {
        return Attribute::get(function (): float {
            if ($this->flow->annual_amount <= 0) {
                return 0.0;
            }

            return $this->annual_amount / 12 * ($this->flow->current_monthly_amount * 12 / $this->flow->annual_amount);
        });
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'flow_id' => $this->flow_id,
            'account_id' => $this->account_id,
            'account_name' => $this->account?->name,
            'type' => $this->type,
            'section' => $this->section,
            'label' => $this->label,
            'name' => $this->name,
            'basis' => $this->basis,
            'amount' => $this->amount,
            'per_paycheck' => round($this->per_paycheck, 2),
            'annual_amount' => round($this->annual_amount, 2),
            'current_monthly_amount' => round($this->current_monthly_amount, 2),
        ]);
    }

    // Relationships

    /** @return BelongsTo<Flow, $this> */
    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }

    /** @return BelongsTo<Holding, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Holding::class, 'account_id');
    }
}
