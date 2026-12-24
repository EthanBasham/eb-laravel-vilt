<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Database\Factories\Finance\FollowedPlanFactory;

/**
 * The Operation Plan the user has set out to follow, as it stood that day:
 * what it expected to have at the end of each year. A plan itself is worked
 * out afresh from today's balances every time, so it is always on course;
 * this is what the months since are measured against, and it does not move.
 *
 * Money is every account and the cash; net worth is that with property and
 * less debts. Both in the dollars of the day, as balances are.
 *
 * Written by PlanTracker::follow().
 *
 * @property-read bool $is_edited
 */
#[Fillable(['user_id', 'operation_plan_id', 'name', 'followed_at', 'opening_money', 'opening_net_worth', 'money', 'net_worth', 'spread'])]
class FollowedPlan extends OwnedModel
{
    /** @use HasFactory<FollowedPlanFactory> */
    use HasFactory;

    protected $table = 'fin_followed_plans';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'followed_at' => 'datetime',
            'opening_money' => 'float',
            'opening_net_worth' => 'float',
            'money' => 'array',
            'net_worth' => 'array',
            'spread' => 'array',
        ];
    }

    /**
     * What the plan expected at a moment, taking each year's change to come
     * evenly through it. Null before it was followed or after it ends.
     *
     * @param  'money'|'net_worth'  $figure
     */
    public function expectedAt(Carbon $at, string $figure): ?float
    {
        $ending = $this->{$figure}[$at->year] ?? null;

        if ($ending === null || $at->lt($this->followed_at)) {
            return null;
        }

        $isFirst = $at->year === $this->followed_at->year;
        $from = $isFirst ? $this->followed_at : $at->copy()->startOfYear();
        $opening = $isFirst ? $this->{"opening_{$figure}"} : $this->{$figure}[$at->year - 1];
        $length = $from->diffInSeconds($at->copy()->endOfYear());

        return $opening + ($ending - $opening) * ($length > 0 ? min(1.0, $from->diffInSeconds($at) / $length) : 1.0);
    }

    /**
     * The money left at a moment in a bad and in a good market, eight in ten
     * landing between. The spread opens with the square root of the time in
     * the first year, as chance does, and by the year's own figures after.
     *
     * @return array{low: float, high: float}|null
     */
    public function marketsAt(Carbon $at): ?array
    {
        $expected = $this->expectedAt($at, 'money');

        if ($expected === null || $this->spread === []) {
            return null;
        }

        $years = $this->followed_at->diffInDays($at) / 365.25;
        $index = min((int) floor($years), count($this->spread) - 1);
        $before = $index === 0 ? [1.0, 1.0] : $this->spread[$index - 1];
        $part = min(1.0, $years - $index);
        $part = $index === 0 ? sqrt($part) : $part;
        $share = fn (int $end): float => $before[$end] + ($this->spread[$index][$end] - $before[$end]) * $part;

        return ['low' => $expected * $share(0), 'high' => $expected * $share(1)];
    }

    /** Whether the plan has been changed since: what was expected is of the plan before. */
    protected function isEdited(): Attribute
    {
        return Attribute::get(fn (): bool => $this->operationPlan?->updated_at?->gt($this->followed_at) ?? false);
    }

    // Relationships

    /** @return BelongsTo<OperationPlan, $this> */
    public function operationPlan(): BelongsTo
    {
        return $this->belongsTo(OperationPlan::class);
    }
}
