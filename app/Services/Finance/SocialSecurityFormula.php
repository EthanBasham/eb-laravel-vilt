<?php

namespace App\Services\Finance;

/**
 * The Social Security benefit formula: an earnings record in, a full benefit
 * (the primary insurance amount, what is paid at full retirement age) out,
 * in the dollars of the year the person turns 62. The rules and the national
 * figures are config `finance.social_security.earnings`.
 *
 * Years past the last published average wage are projected at
 * `$wageGrowthRate`, and so are the wage bases, quarters of coverage and bend
 * points that follow from them. The national figures are what make a far-off
 * benefit uncertain as much as the earnings are.
 *
 * Earnings in or after the year someone turns 62 are counted, as SSA's
 * yearly recomputation counts them, against the bend points of that year.
 * Not modelled: a birthday on 1 January (counted with the year before),
 * disability, and earnings from work not covered by Social Security.
 */
class SocialSecurityFormula
{
    /** @var array<int, float> Every average wage worked out so far, known or projected. */
    private array $averageWages;

    /** @var array<int, float> Every wage base worked out so far, known or projected. */
    private array $wageBases;

    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param  float  $wageGrowthRate  A year's growth of the average wage past the last published, in percent.
     */
    public function __construct(private float $wageGrowthRate)
    {
        $this->config = config('finance.social_security.earnings');
        $this->averageWages = array_map('floatval', $this->config['average_wages']);
        $this->wageBases = array_map('floatval', $this->config['wage_bases']);
    }

    /** The last year whose average wage is published rather than projected. */
    public function latestKnownAverageWageYear(): int
    {
        return max(array_keys($this->config['average_wages']));
    }

    /** The last year whose wage base is announced rather than projected. */
    public function latestKnownWageBaseYear(): int
    {
        return max(array_keys($this->config['wage_bases']));
    }

    /** The national average wage index for a year: published, or projected from the last that is. */
    public function averageWage(int $year): float
    {
        if (! isset($this->averageWages[$year])) {
            $first = min(array_keys($this->averageWages));
            $last = max(array_keys($this->averageWages));

            if ($year < $first) {
                return $this->averageWages[$first];
            }

            for ($next = $last + 1; $next <= $year; $next++) {
                $this->averageWages[$next] = $this->averageWages[$next - 1] * (1 + $this->wageGrowthRate / 100);
            }
        }

        return $this->averageWages[$year];
    }

    /**
     * The most a year's earnings count for: announced, or moved from 1994's
     * by the average wage two years earlier, and never below the year before.
     */
    public function wageBase(int $year): float
    {
        if (! isset($this->wageBases[$year])) {
            $first = min(array_keys($this->wageBases));

            if ($year < $first) {
                return $this->wageBases[$first];
            }

            $formula = $this->config['wage_base_formula'];

            $this->wageBases[$year] = max(
                $this->wageBase($year - 1),
                $this->indexed($formula['amount'], $formula['base_year'], $year - 2, $formula['round_to']),
            );
        }

        return $this->wageBases[$year];
    }

    /** The earnings that buy one quarter of coverage in a year. */
    public function quarterOfCoverage(int $year): float
    {
        $quarter = $this->config['quarter_of_coverage'];

        if ($year < $quarter['from']) {
            return (float) $this->config['early_quarter_amount'];
        }

        return $this->indexed($quarter['amount'], $quarter['base_year'], $year - 2, $quarter['round_to']);
    }

    /**
     * The two bend points of the benefit formula for someone who turns 62
     * in `$eligibilityYear`.
     *
     * @return array{0: float, 1: float}
     */
    public function bendPoints(int $eligibilityYear): array
    {
        $bends = $this->config['bend_points'];

        return [
            $this->indexed($bends['amounts'][0], $bends['base_year'], $eligibilityYear - 2, 1),
            $this->indexed($bends['amounts'][1], $bends['base_year'], $eligibilityYear - 2, 1),
        ];
    }

    /**
     * The full benefit an earnings record comes to.
     *
     * Each year's earnings are capped at its wage base, then those before the
     * year the person turns 60 are raised by the growth of the average wage
     * from their year to that one. The best 35 years, zeros included when
     * there are fewer, over 420 months, rounded down to the dollar, are the
     * average indexed monthly earnings (AIME); the bend points turn that into
     * the benefit, rounded down to the dime. A record short of 40 quarters of
     * coverage earns nothing on its own.
     *
     * @param  array<int, float>  $earnings  year => covered earnings, before any cap.
     * @return array{eligibility_year: int, indexing_year: int, bend_points: array{0: float, 1: float}, aime: float, pia: float, credits: int, is_insured: bool, insured_year: int|null, zero_years: int, years: list<array{year: int, earned: float, capped: float, factor: float, indexed: float, credits: int, is_counted: bool}>}
     */
    public function benefit(array $earnings, int $birthYear): array
    {
        ksort($earnings);

        $eligibilityYear = $birthYear + $this->config['eligibility_age'];
        $indexingYear = $birthYear + $this->config['indexing_age'];
        $indexingWage = $this->averageWage($indexingYear);

        $years = [];
        $credits = 0;
        $insuredYear = null;

        foreach ($earnings as $year => $earned) {
            $capped = min(max(0.0, $earned), $this->wageBase($year));
            $factor = $year < $indexingYear ? $indexingWage / $this->averageWage($year) : 1.0;
            $yearCredits = (int) min(4, floor($capped / $this->quarterOfCoverage($year)));
            $credits += $yearCredits;

            if ($insuredYear === null && $credits >= $this->config['credits_needed']) {
                $insuredYear = $year;
            }

            $years[] = [
                'year' => $year,
                'earned' => round($earned, 2),
                'capped' => round($capped, 2),
                'factor' => round($factor, 7),
                'indexed' => round($capped * $factor, 2),
                'credits' => $yearCredits,
                'is_counted' => false,
            ];
        }

        // The best years, the latest first among equals so a tie counts the
        // year a person is likelier to recognise.
        $ranked = $years;
        uasort($ranked, fn (array $a, array $b): int => [$b['indexed'], $b['year']] <=> [$a['indexed'], $a['year']]);
        $best = array_slice(array_keys(array_filter($ranked, fn (array $year): bool => $year['indexed'] > 0)), 0, $this->config['years_counted'], true);

        foreach ($best as $index) {
            $years[$index]['is_counted'] = true;
        }

        $total = array_sum(array_map(fn (int $index): float => $years[$index]['indexed'], $best));
        $aime = floor($total / ($this->config['years_counted'] * 12));
        $bendPoints = $this->bendPoints($eligibilityYear);
        $isInsured = $insuredYear !== null;

        return [
            'eligibility_year' => $eligibilityYear,
            'indexing_year' => $indexingYear,
            'bend_points' => $bendPoints,
            'aime' => $aime,
            'pia' => $isInsured ? $this->pia($aime, $bendPoints) : 0.0,
            'credits' => $credits,
            'is_insured' => $isInsured,
            'insured_year' => $insuredYear,
            'zero_years' => $this->config['years_counted'] - count($best),
            'years' => $years,
        ];
    }

    /**
     * The benefit formula itself: a share of each band of the AIME, rounded
     * down to the dime.
     *
     * @param  array{0: float, 1: float}  $bendPoints
     */
    public function pia(float $aime, array $bendPoints): float
    {
        [$first, $second, $third] = array_map(fn (int|float $percent): float => $percent / 100, $this->config['formula']);
        [$lower, $upper] = $bendPoints;

        $amount = $first * min($aime, $lower)
            + $second * max(0.0, min($aime, $upper) - $lower)
            + $third * max(0.0, $aime - $upper);

        return floor(round($amount, 4) * 10) / 10;
    }

    /**
     * A figure set in a base year, moved by the growth of the average wage
     * from then to `$year`, to the nearest `$roundTo`.
     */
    private function indexed(float $amount, int $baseYear, int $year, int $roundTo): float
    {
        return round($amount * $this->averageWage($year) / $this->averageWage($baseYear) / $roundTo) * $roundTo;
    }
}
