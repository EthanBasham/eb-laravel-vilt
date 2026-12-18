<?php

namespace App\Services\Finance;

/**
 * What may be put into one kind of account in a year: the limit the IRS has
 * set for it, or for a year past the latest known, that latest limit and
 * what it is projected to have risen by since; and the catch-up for each person sharing the limit who is old
 * enough. See config `finance.contribution_limits`.
 */
class ContributionLimits
{
    /**
     * @param  string  $kind  A key of `finance.contribution_limits`.
     * @param  list<int>  $ages  The age of each person sharing the limit: one
     *                           for an IRA or a 401(k), each HSA owner's for
     *                           a family HSA.
     * @return array{current: float, increase: float, catch_up: float, total: float}
     */
    public function for(string $kind, int $year, array $ages): array
    {
        $config = config("finance.contribution_limits.{$kind}");
        $known = $config['known'];
        $latest = max(array_keys($known));
        // A year the IRS has set is its own figure, with nothing projected
        // on it, even once a later year is known; past the latest, the
        // latest's, raised as projected.
        $figures = $known[$year] ?? $known[$latest];
        $current = (float) $figures['base'];

        $base = isset($known[$year])
            ? $current
            : $this->projectedBase($current, max(0, $year - $latest), $config['projection']);

        $catchUp = array_sum(array_map(fn (int $age): float => $this->catchUp($config, $figures, $age), $ages));

        return [
            'current' => $current,
            'increase' => $base - $current,
            'catch_up' => $catchUp,
            'total' => $base + $catchUp,
        ];
    }

    /** The latest tax year whose figures are known. */
    public function latestKnownYear(string $kind): int
    {
        return max(array_keys(config("finance.contribution_limits.{$kind}.known")));
    }

    /**
     * One person's catch-up: the super catch-up inside its ages, otherwise
     * the ordinary one from its age.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, int|float>  $figures
     */
    private function catchUp(array $config, array $figures, int $age): float
    {
        [$superFrom, $superTo] = $config['super_catch_up_ages'] ?? [null, null];

        if ($superFrom !== null && $age >= $superFrom && $age <= $superTo && isset($figures['super_catch_up'])) {
            return (float) $figures['super_catch_up'];
        }

        if ($age >= (int) $config['catch_up_age']) {
            return (float) $figures['catch_up'];
        }

        return 0.0;
    }

    /**
     * The base limit `$years` after the latest year known: `step` every
     * `every` years, and with `until`, only until it reaches that, then
     * `then_step` every `then_every` years, counted from the year it got
     * there.
     *
     * @param  array{step: int|float, every: int, until?: int|float, then_step?: int|float, then_every?: int}  $projection
     */
    private function projectedBase(float $base, int $years, array $projection): float
    {
        $steps = intdiv($years, $projection['every']);

        if (! isset($projection['until'])) {
            return $base + $steps * $projection['step'];
        }

        $stepsToUntil = $base < $projection['until'] ? (int) ceil(($projection['until'] - $base) / $projection['step']) : 0;

        if ($steps < $stepsToUntil) {
            return $base + $steps * $projection['step'];
        }

        $since = $years - $stepsToUntil * $projection['every'];

        return $base + $stepsToUntil * $projection['step'] + intdiv($since, $projection['then_every']) * $projection['then_step'];
    }
}
