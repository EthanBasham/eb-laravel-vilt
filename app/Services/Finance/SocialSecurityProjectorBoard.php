<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Outlook;
use App\Models\Finance\Profile;
use App\Models\Finance\SocialSecurityEarning;
use App\Models\User;

/**
 * The Social Security projector: each person's full benefit (what is paid
 * at full retirement age) worked out of their earnings record, past and
 * projected, by SocialSecurityFormula.
 *
 * The past is typed in from the statement and saved
 * (SocialSecurityEarning), a year to a row, up to last year. This year and
 * those after come from the income flows under the outlook chosen: each W-2
 * wage and self-employment income, the share of it Social Security counts
 * (Flow::covered_share), on the record of whoever earns it (Flow::earner).
 * A spouse is projected only when the profile has one.
 *
 * The benefit comes out in the dollars of the year the person turns 62 and
 * rises with the cost of living after that, taken here to be the outlook's
 * inflation (the profile's with no outlook), as the account projectors take
 * it. In today's dollars it is that benefit with the inflation between now
 * and then taken out: the figure the Retirement Strategizer's Social
 * Security tab reads, which this tool can write there.
 *
 * Wages nationally grow at the wage growth set, by default a point over
 * inflation. A benefit follows the wages, not prices, up to 62, so the
 * higher that is against inflation, the larger the benefit in today's
 * dollars.
 */
class SocialSecurityProjectorBoard
{
    /** How far above inflation the national average wage grows, unless told otherwise. */
    public const REAL_WAGE_GROWTH = 1.0;

    /** The first age a record is shown from. */
    private const FIRST_WORKING_AGE = 16;

    public function __construct(
        private Fleet $fleet,
        private OutlookBoard $outlooks,
        private SocialSecurityBoard $claims,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function for(User $user, array $input): array
    {
        $projection = $this->project($user, $input);
        $profile = $projection['profile'];
        $formula = $projection['formula'];

        return [
            'options' => $projection['options'],
            'has_birth_date' => $profile->birth_date !== null,
            'has_spouse' => $profile->spouse_birth_date !== null,
            'this_year' => now()->year,
            'inflation_rate' => $projection['inflation_rate'],
            'wage_growth' => $projection['wage_growth'],
            'default_wage_growth' => round($projection['inflation_rate'] + self::REAL_WAGE_GROWTH, 2),
            'latest_known' => [
                'average_wage' => $formula->latestKnownAverageWageYear(),
                'wage_base' => $formula->latestKnownWageBaseYear(),
            ],
            'outlooks' => Outlook::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name', 'inflation_rate'])->values(),
            'people' => array_values($projection['people']),
            'spousal_top_up' => $this->spousalTopUp($projection['people']),
        ];
    }

    /**
     * Whether either person's own full benefit is less than the spousal
     * share (half) of the other's, and by how much it would be topped up at
     * full retirement age, in today's dollars. What it comes to in the end
     * depends on when each claims: the Retirement Strategizer works that
     * out. Null with no spouse, or when neither falls short.
     *
     * @param  array<string, array<string, mixed>>  $people
     * @return array{person: string, other: string, own: float, share: float, top_up: float}|null
     */
    public function spousalTopUp(array $people): ?array
    {
        if (! isset($people['spouse'])) {
            return null;
        }

        $lower = $people['self']['pia_today'] <= $people['spouse']['pia_today'] ? 'self' : 'spouse';
        $other = $lower === 'self' ? 'spouse' : 'self';
        $share = round($people[$other]['pia_today'] * config('finance.social_security.spousal_share'), 2);
        $own = $people[$lower]['pia_today'];

        if ($own >= $share) {
            return null;
        }

        return ['person' => $lower, 'other' => $other, 'own' => $own, 'share' => $share, 'top_up' => round($share - $own, 2)];
    }

    /**
     * Each person's projected benefit, keyed by person, with what it was
     * worked out under.
     *
     * @param  array<string, mixed>  $input
     * @return array{profile: Profile, formula: SocialSecurityFormula, options: array{outlook: int|null, wage_growth: float|null}, inflation_rate: float, wage_growth: float, people: array<string, array<string, mixed>>}
     */
    public function project(User $user, array $input): array
    {
        $profile = Profile::for($user);

        $outlook = is_numeric($input['outlook'] ?? null)
            ? Outlook::query()->onlyOwnedBy($user)->with('outlookFlows')->find((int) $input['outlook'])
            : null;
        $inflationRate = (float) ($outlook?->inflation_rate ?? $profile->inflation_rate);
        // Blank follows inflation.
        $givenGrowth = is_numeric($input['wage_growth'] ?? null) ? min(15.0, max(-5.0, (float) $input['wage_growth'])) : null;
        $wageGrowth = $givenGrowth ?? round($inflationRate + self::REAL_WAGE_GROWTH, 2);

        $formula = new SocialSecurityFormula($wageGrowth);
        $projected = $this->projectedEarnings($user, $profile, $outlook, $inflationRate);

        $people = ['self' => ['label' => 'You', 'birth_year' => $profile->birth_year]];

        if ($profile->spouse_birth_date !== null) {
            $people['spouse'] = ['label' => 'Spouse', 'birth_year' => $profile->spouse_birth_date->year];
        }

        foreach ($people as $key => $person) {
            // The last age worth stopping at: the profile's retirement age,
            // when every wage projected stops; for a spouse, their age then.
            $lastStopAge = $profile->retirement_year - $person['birth_year'];

            $people[$key] = $this->person($user, $key, $person['label'], $person['birth_year'], $projected[$key] ?? [], $formula, $inflationRate, $profile, $lastStopAge);
        }

        return [
            'profile' => $profile,
            'formula' => $formula,
            'options' => ['outlook' => $outlook?->id, 'wage_growth' => $givenGrowth],
            'inflation_rate' => $inflationRate,
            'wage_growth' => $wageGrowth,
            'people' => $people,
        ];
    }

    /**
     * One person's record and the benefit it comes to.
     *
     * @param  array<int, float>  $projected  year => covered earnings from the flows, this year on.
     * @param  int  $lastStopAge  The last age `by_stop_age` runs to.
     * @return array<string, mixed>
     */
    private function person(User $user, string $key, string $label, int $birthYear, array $projected, SocialSecurityFormula $formula, float $inflationRate, Profile $profile, int $lastStopAge): array
    {
        $thisYear = now()->year;
        $record = SocialSecurityEarning::recordFor($user, $key);
        $firstYear = min([...array_keys($record), $birthYear + self::FIRST_WORKING_AGE]);
        // Past 70 nothing more can raise it.
        $lastYear = max($thisYear, $birthYear + config('finance.social_security.latest_age') - 1);

        $earnings = [];

        foreach (range($firstYear, $lastYear) as $year) {
            $earnings[$year] = $year < $thisYear ? ($record[$year] ?? 0.0) : ($projected[$year] ?? 0.0);
        }

        $benefit = $formula->benefit($earnings, $birthYear);
        $fullAge = $this->claims->fullRetirementAge($birthYear);
        $fullAgeYear = $birthYear + intdiv($fullAge, 12);
        $price = fn (int $year): float => (1 + $inflationRate / 100) ** ($year - $thisYear);

        /*
         * The full benefit for stopping work at each age from now to the
         * last: no earnings projected from the year that age is reached,
         * as a retirement age stops them everywhere else. The record of the
         * past is left as it is.
         */
        $byStopAge = [];

        foreach (range($thisYear - $birthYear, max($thisYear - $birthYear, $lastStopAge)) as $stopAge) {
            $stopYear = $birthYear + $stopAge;
            $kept = [];

            foreach ($earnings as $year => $earned) {
                $kept[$year] = $year >= $thisYear && $year >= $stopYear ? 0.0 : $earned;
            }

            $stopped = $formula->benefit($kept, $birthYear);

            $byStopAge[] = [
                'age' => $stopAge,
                'year' => $stopYear,
                'pia_today' => round($stopped['pia'] / $price($stopped['eligibility_year']), 2),
                'pia_at_full_age' => round($stopped['pia'] * $price($fullAgeYear) / $price($stopped['eligibility_year']), 2),
                'is_insured' => $stopped['is_insured'],
            ];
        }

        return [
            'key' => $key,
            'label' => $label,
            'birth_year' => $birthYear,
            'full_age' => ['years' => intdiv($fullAge, 12), 'months' => $fullAge % 12],
            'full_age_year' => $fullAgeYear,
            ...array_diff_key($benefit, ['years' => true]),
            // Rising with the cost of living from 62, so the same in today's
            // dollars at any age after.
            'pia_at_full_age' => round($benefit['pia'] * $price($fullAgeYear) / $price($benefit['eligibility_year']), 2),
            'pia_today' => round($benefit['pia'] / $price($benefit['eligibility_year']), 2),
            // What the Retirement Strategizer has now, to set beside it.
            'saved_benefit' => $key === 'self' ? $profile->ss_monthly_benefit : $profile->spouse_ss_monthly_benefit,
            'by_stop_age' => $byStopAge,
            'years' => array_map(fn (array $year): array => [
                ...$year,
                'age' => $year['year'] - $birthYear,
                'source' => $year['year'] < $thisYear ? (isset($record[$year['year']]) ? 'record' : 'none') : 'projected',
                'wage_base' => $formula->wageBase($year['year']),
                // A projected year's earnings with the inflation to it taken
                // out, for the page to show in today's dollars. Past years
                // stay as the statement gives them, and the formula always
                // works in each year's own.
                'earned_today' => $year['year'] < $thisYear ? null : round($year['earned'] / $price($year['year']), 2),
            ], $benefit['years']),
        ];
    }

    /**
     * Each person's covered earnings, year by year from this one, as the
     * outlook projects their W-2 wages and self-employment income.
     *
     * @return array<string, array<int, float>>
     */
    private function projectedEarnings(User $user, Profile $profile, ?Outlook $outlook, float $inflationRate): array
    {
        /** @var Collection<int, array<string, mixed>> $rows */
        $rows = $this->outlooks->rows($this->fleet->flows($user), $outlook?->outlookFlows ?? collect(), $profile, $inflationRate);
        $earnings = [];

        foreach ($rows as $row) {
            if ($row['direction'] !== 'income' || ($row['covered_share'] ?? 0.0) <= 0) {
                continue;
            }

            foreach ($row['series'] as $point) {
                $earnings[$row['earner']][$point['year']] = ($earnings[$row['earner']][$point['year']] ?? 0.0) + $point['amount'] * $row['covered_share'];
            }
        }

        return $earnings;
    }
}
