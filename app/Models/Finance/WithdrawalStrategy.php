<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use Database\Factories\Finance\WithdrawalStrategyFactory;

/**
 * One way of drawing the retirement accounts down: the order the buckets are
 * emptied in, what a year sets out to spend, and the outlook it is run on.
 * The inflation and growth it is run under are that outlook's, or the
 * profile's and the accounts' own as entered.
 *
 * It can also try a retirement age and a Social Security claiming strategy
 * of its own. Those apply to its own run and nowhere else: the profile and
 * the Social Security income on Income & expenses stay as they are.
 *
 * Settings only; the figures are worked out by WithdrawalBoard.
 *
 * @property-read string $kind_label
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'outlook_id', 'name', 'kind', 'fill_rate', 'spending_rule', 'spending_amount', 'spending_percent', 'retirement_age', 'social_security_strategy_id'])]
class WithdrawalStrategy extends OwnedModel
{
    /** @use HasFactory<WithdrawalStrategyFactory> */
    use HasFactory;

    protected $table = 'fin_withdrawal_strategies';

    /**
     * A strategy spends what the projection says unless it sets a rule.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'spending_rule' => 'projection',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fill_rate' => 'float',
            'spending_amount' => 'float',
            'spending_percent' => 'float',
            'retirement_age' => 'integer',
            'social_security_strategy_id' => 'integer',
        ];
    }

    /**
     * One strategy for each order, all covering what the projection needs,
     * so there is something to compare before anything has been decided.
     */
    public static function createStarters(User $user): void
    {
        DB::transaction(function () use ($user): void {
            foreach (config('finance.withdrawal_strategies') as $key => $kind) {
                static::query()->create(['user_id' => $user->id, 'name' => $kind['label'], 'kind' => $key]);
            }
        });
    }

    /** A saved copy, to try a variation on. */
    public function duplicate(): static
    {
        $copy = $this->replicate()->fill(['name' => static::copyName($this->name)]);
        $copy->save();

        return $copy;
    }

    protected function kindLabel(): Attribute
    {
        return Attribute::get(fn (): string => config("finance.withdrawal_strategies.{$this->kind}.label", $this->kind));
    }

    /** The settings as saved, nulls and all: what the edit form is filled from. */
    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'name' => $this->name,
            'kind' => $this->kind,
            'kind_label' => $this->kind_label,
            'outlook_id' => $this->outlook_id,
            'fill_rate' => $this->fill_rate,
            'spending_rule' => $this->spending_rule,
            'spending_amount' => $this->spending_amount,
            'spending_percent' => $this->spending_percent,
            // Null on either is as entered.
            'retirement_age' => $this->retirement_age,
            'social_security_strategy_id' => $this->social_security_strategy_id,
        ]);
    }

    // Scopes

    /** As added, so a new strategy takes the next column and the next colour. */
    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('id');
    }

    // Relationships

    /** @return BelongsTo<Outlook, $this> */
    public function outlook(): BelongsTo
    {
        return $this->belongsTo(Outlook::class);
    }

    /** @return BelongsTo<SocialSecurityStrategy, $this> */
    public function socialSecurityStrategy(): BelongsTo
    {
        return $this->belongsTo(SocialSecurityStrategy::class);
    }
}
