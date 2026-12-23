<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Models\Finance\Flow;
use App\Models\Finance\Profile;
use App\Models\Finance\SocialSecurityStrategy;
use App\Models\User;

/**
 * Turns a claiming strategy into the Social Security income the rest of the
 * sub-project reads: one flow a person, starting the month they claim, at
 * what they would be paid on their own record in today's dollars, rising by
 * the strategy's COLA. A spousal top-up is a second flow, because it starts
 * later — once both have claimed — and folded into the first it would be paid
 * for every month before that as well.
 *
 * The flows it writes are found again by name, so applying a second strategy
 * replaces the first's rather than adding to it. A Social Security income
 * under any other name is someone's own, and is left alone.
 *
 * write() saves them, which is what applying a strategy does. claimedUnder()
 * only puts them among flows already listed, for a projection to try a
 * strategy without the records changing; the two come to the same figures.
 *
 * What it cannot say: a flow is one amount on one schedule, so the step up a
 * survivor takes to the larger benefit is not written. Each flow ends with
 * the year its own person is planned to.
 */
class SocialSecurityFlows
{
    /** The names the written flows go by, keyed as SocialSecurityBoard keys its people. */
    public const NAMES = ['self' => 'Social Security', 'spouse' => 'Social Security (spouse)'];

    /** The names of the spousal top-ups, which begin later than the benefit they are added to. */
    public const TOP_UP_NAMES = ['self' => 'Social Security (spousal top-up)', 'spouse' => 'Social Security (spouse, spousal top-up)'];

    public function __construct(
        private SocialSecurityBoard $board,
    ) {}

    /**
     * @return int How many flows were written.
     */
    public function write(User $user, SocialSecurityStrategy $strategy): int
    {
        $taxedPortion = $this->board->for($user)['strategies']->firstWhere('id', $strategy->id)['summary']['taxable_share'] ?? 85.0;
        $incomes = $this->incomes($strategy, Profile::for($user), $taxedPortion);

        return DB::transaction(fn (): int => array_sum(array_map(
            fn (string $name, ?array $attributes): int => $this->put($user, $name, $attributes),
            array_keys($incomes), $incomes,
        )));
    }

    /**
     * The flows as they would be listed had the strategy been applied, with
     * nothing saved: its incomes in place of those an earlier one wrote.
     * One replaced keeps its id, so an outlook's settings for it still
     * apply, as they would after write().
     *
     * The benefit's taxed portion is a flat 85%: meant for a caller that
     * works out the tax itself (OutlookBoard::yearly()'s
     * `$socialSecurityWhole`), as the retirement tabs do.
     *
     * @param  Collection<int, Flow>  $flows  As listed — Fleet::flows(). Left as they are.
     * @param  Profile  $profile  The one projected with, under its outlook.
     * @return Collection<int, Flow>
     */
    public function claimedUnder(Collection $flows, SocialSecurityStrategy $strategy, Profile $profile): Collection
    {
        $incomes = $this->incomes($strategy, $profile, 85.0);

        $replace = function (Collection $listed) use (&$replace, &$incomes): Collection {
            return $listed->map(function (Flow $flow) use (&$replace, &$incomes): ?Flow {
                if ($flow->category === 'social_security' && array_key_exists($flow->name, $incomes)) {
                    $attributes = $incomes[$flow->name];
                    unset($incomes[$flow->name]);

                    return $attributes === null ? null : $this->unsaved(clone $flow, $attributes);
                }

                if ($flow->children->isEmpty()) {
                    return $flow;
                }

                return (clone $flow)->setRelation('children', $replace($flow->children));
            })->filter()->values();
        };

        $claimed = $replace($flows);
        $id = 0;

        // Whatever had nothing to replace is a new income, under an id no
        // saved flow has.
        foreach (array_filter($incomes) as $name => $attributes) {
            $flow = (new Flow)->forceFill(['id' => --$id, 'user_id' => $profile->user_id, 'name' => $name, 'is_essential' => false]);

            foreach (['holding', 'account', 'card', 'cardReward', 'parent', 'percentOf'] as $relation) {
                $flow->setRelation($relation, null);
            }

            foreach (['children', 'paycheckLines', 'incomeShifts', 'incomeDeferrals', 'incomeAdjustments'] as $relation) {
                $flow->setRelation($relation, $flow->newCollection());
            }

            $claimed->push($this->unsaved($flow, $attributes));
        }

        return $claimed;
    }

    /**
     * What a strategy pays, as the attributes of the flows that carry it,
     * by the names they go by. Null is a benefit that comes to nothing.
     *
     * @return array<string, array<string, mixed>|null>
     */
    private function incomes(SocialSecurityStrategy $strategy, Profile $profile, float $taxedPortion): array
    {
        $people = $this->board->people($profile);
        $incomes = [];

        foreach ($this->board->claims($strategy, $people) as $key => $claim) {
            $shared = [
                'direction' => 'income',
                'category' => 'social_security',
                'frequency' => 'monthly',
                // With no COLA of its own, the benefit follows inflation
                // — whichever the tool projecting it runs at.
                'annual_growth_rate' => $strategy->cola_rate ?? $profile->inflation_rate,
                'is_inflation_adjusted' => $strategy->cola_rate === null,
                'taxation' => config('finance.flow_categories.income.social_security.taxation'),
                'taxed_portion' => $taxedPortion,
                'ends_on' => "{$people[$key]['death_year']}-12-31",
            ];

            $incomes[self::NAMES[$key]] = $claim['own'] <= 0 ? null
                : [...$shared, 'amount' => round($claim['own'], 2), 'starts_on' => $claim['starts_on']];

            $incomes[self::TOP_UP_NAMES[$key]] = $claim['top_up'] <= 0 ? null : [
                ...$shared,
                'amount' => round($claim['top_up'], 2),
                'starts_on' => Carbon::create(intdiv($claim['top_up_month'], 12), $claim['top_up_month'] % 12 + 1, 1)->toDateString(),
            ];
        }

        return $incomes;
    }

    /**
     * A flow carrying these attributes for a projection to read. It counts as
     * a record that does not exist, so saving it by mistake cannot overwrite
     * the one it stands in for.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function unsaved(Flow $flow, array $attributes): Flow
    {
        $flow->exists = false;

        return $flow->forceFill($attributes);
    }

    /**
     * Writes one of the flows, replacing the one an earlier strategy wrote
     * under the same name. Nothing to be paid is no income at all, and takes
     * that earlier one away. Says how many flows it left written: one or none.
     *
     * @param  array<string, mixed>|null  $attributes
     */
    private function put(User $user, string $name, ?array $attributes): int
    {
        $existing = Flow::query()->onlyOwnedBy($user)->where('category', 'social_security')->where('name', $name)->first();

        if ($attributes === null) {
            $existing?->delete();

            return 0;
        }

        if ($existing) {
            $existing->update($attributes);

            return 1;
        }

        Flow::query()->create([...$attributes, 'user_id' => $user->id, 'name' => $name, 'is_essential' => false]);

        return 1;
    }
}
