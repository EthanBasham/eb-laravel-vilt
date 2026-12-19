<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Flow;
use App\Models\Finance\Profile;
use Closure;

/**
 * Income tax on ordinary income: federal from the tables in config/finance.php,
 * state and local from the profile's own.
 *
 * A planning estimate, not a return: it knows the standard deduction and the
 * seven brackets and little else. No credits, no NIIT, no IRMAA. State and
 * local tax are added from the brackets a profile carries — see
 * stateAndLocalTax() — and flowTaxFor() adds the two things a household's
 * incomes need that one ordinary-income figure does not: payroll tax and the
 * long-term capital gains brackets.
 *
 * A profile may carry its own standard deduction. The methods that are given
 * a profile use it; the ones given only a filing status use the built-in
 * figure unless the instance came from forProfile().
 *
 * The methods that take an `$age` add the additional standard deduction for
 * the aged from 65, on top of whichever deduction that is. On a joint return
 * it is taken for both spouses, as though they were the same age.
 *
 * `$index` scales every threshold and the deduction together, which is how a
 * future year is modelled: the IRS indexes the tables to inflation each year,
 * so a projection that held them still would drift everyone into higher
 * brackets on nothing but inflated dollars.
 */
class TaxCalculator
{
    /**
     * The part of a W-2 wage taken out ahead of income tax but not payroll
     * tax — a traditional 401(k) deduction — as a key of flowTaxFor()'s
     * `$amounts`. Not in config flow_taxations: no flow is taxed this way
     * on its own; splitWages() makes it out of one that is.
     */
    public const PAYROLL_ONLY = 'payroll_only';

    /** @var array<string, array{deduction: float, brackets: list<array{0: int|float, 1: int|float|null}>}> */
    private array $tables = [];

    /** A profile's own standard deduction, in place of the table's. */
    private ?float $deduction = null;

    /**
     * This calculator with the profile's own standard deduction, when it has
     * one, in place of the built-in figure — for every method that is only
     * told a filing status.
     */
    public function forProfile(Profile $profile): static
    {
        $calculator = clone $this;
        $calculator->tables = [];
        $calculator->deduction = $profile->standard_deduction;

        return $calculator;
    }

    public function tax(float $grossIncome, string $status, float $index = 1.0, ?int $age = null): float
    {
        $taxable = max(0.0, $grossIncome - $this->deduction($status, $index, $age));

        return $this->progressive($taxable, $this->brackets($status), $index);
    }

    /**
     * State plus local income tax, from the brackets saved on the profile.
     *
     * Each is the same arithmetic as the federal tax with its own deduction
     * and table, applied to the same income. That is cruder than it sounds:
     * states define taxable income their own way. This method excludes
     * nothing; flowTaxFor() applies the chosen state's exclusions (config
     * `finance.tax.states.*.exclusions`: New York's Social Security and up to
     * $20,000 of pension and IRA income) before calling the same brackets.
     */
    public function stateAndLocalTax(float $grossIncome, Profile $profile, float $index = 1.0): float
    {
        return $this->stateAndLocalTaxFor($profile)($grossIncome, $index);
    }

    /**
     * stateAndLocalTax() for one profile, as a function of income alone.
     *
     * For a caller that taxes the same profile thousands of times — the
     * Retirement Strategizer's optimiser. Reading the brackets off the model
     * decodes their JSON on every access, which is nothing once and most of
     * the run time in a loop; this reads them once and closes over the result.
     *
     * @return Closure(float, float=): float
     */
    public function stateAndLocalTaxFor(Profile $profile): Closure
    {
        $stateDeduction = $profile->state_deduction;
        $stateBrackets = $this->pairs($profile->state_brackets);
        $localDeduction = $profile->local_deduction;
        $localBrackets = $this->pairs($profile->local_brackets);

        return fn (float $grossIncome, float $index = 1.0): float => $this->progressive(max(0.0, $grossIncome - $stateDeduction * $index), $stateBrackets, $index)
            + $this->progressive(max(0.0, $grossIncome - $localDeduction * $index), $localBrackets, $index);
    }

    /**
     * totalTax() for one profile, as a function of income alone. See
     * stateAndLocalTaxFor() for why.
     *
     * @return Closure(float, float=): float
     */
    public function totalTaxFor(Profile $profile): Closure
    {
        $status = $profile->filing_status;
        $federal = $this->forProfile($profile);
        $stateAndLocal = $this->stateAndLocalTaxFor($profile);

        return fn (float $grossIncome, float $index = 1.0): float => $federal->tax($grossIncome, $status, $index) + $stateAndLocal($grossIncome, $index);
    }

    /**
     * Tax on a year of a household's incomes, as a function of what each tax
     * treatment came to. See stateAndLocalTaxFor() for why it is a closure.
     *
     * `$amounts` is keyed by treatment (config `finance.flow_taxations`):
     * `['w2' => 90000, 'capital_gains' => 12000]`. Untaxed income is simply
     * left out.
     *
     * Kept blunt on purpose:
     *  - ordinary income, less the standard deduction, goes through the
     *    income-tax brackets;
     *  - capital gains sit on top of it and go through the capital gains
     *    brackets from wherever ordinary income left off, after whatever of
     *    the deduction ordinary income did not use;
     *  - a wage pays the employee's half of payroll tax; self-employment
     *    income pays all of it on 92.35% of the income, nothing below the
     *    minimum. Social Security stops at the wage base, wages first, and
     *    half the self-employment tax comes off ordinary income;
     *  - the qualified business income deduction comes off taxable income
     *    (see config `finance.tax.qbi`);
     *  - state and local tax treat gains as ordinary income, less what the
     *    profile's own state excludes (config `finance.tax.states.*.exclusions`,
     *    only ever the chosen state's): its Social Security, and up to a set
     *    amount of retirement income from an age. Local tax is figured on the
     *    same income, as New York City's is on New York's.
     *
     * A W-2 wage's before-tax deductions are already out of `w2`, by
     * splitWages(): a traditional 401(k)'s share comes in as PAYROLL_ONLY,
     * taxed for payroll alone, and an HSA's or a premium's not at all.
     *
     * `$age` is the filer's age that year, for the additional deduction from
     * 65 and a state's retirement exclusion; null leaves both out.
     *
     * `$kinds` says how much of the taxed income is of the kinds a state may
     * exclude, already counted in `$amounts`: `social_security` (its taxed
     * part) and `retirement` (pensions, and anything from a traditional
     * account) — and `qualified_business`, what the QBI deduction is figured
     * on. Left out, nothing is excluded and there is no QBI deduction.
     * `spouse_wages` and `spouse_self_employed` are the spouse's part of the
     * payroll-taxed income (spousePayroll()), so each earner has a wage base
     * of their own; left out, it is all the owner's.
     *
     * `payroll` is `wage_payroll` plus `self_employment`. `se_deduction` (half
     * the self-employment tax) and `qbi_deduction` are what came off
     * ordinary income on the way to `taxable_ordinary`.
     *
     * @return Closure(array<string, float>, float=, int|null=, array{social_security?: float, retirement?: float, qualified_business?: float, spouse_wages?: float, spouse_self_employed?: float}=): array{income: float, capital_gains: float, payroll: float, wage_payroll: float, self_employment: float, se_deduction: float, qbi_deduction: float, taxable_ordinary: float, state_local: float, total: float}
     */
    public function flowTaxFor(Profile $profile): Closure
    {
        $status = $profile->filing_status;
        $federal = $this->forProfile($profile);
        $brackets = $this->brackets($status);
        $gainsBrackets = $this->capitalGainsBrackets($profile);
        $stateAndLocal = $this->stateAndLocalTaxFor($profile);
        $payrollRate = $profile->se_tax_rate / 100;
        // The Social Security part of the rate; the rest is Medicare.
        $socialSecurityRate = min(config('finance.tax.social_security_rate') / 100, $payrollRate);
        $medicareRate = $payrollRate - $socialSecurityRate;
        $taxations = config('finance.flow_taxations');
        $qbi = config('finance.tax.qbi');
        // Only the chosen state's: none, with no state chosen.
        $exclusions = $profile->state === null ? [] : config("finance.tax.states.{$profile->state}.exclusions", []);

        return function (array $amounts, float $index = 1.0, ?int $age = null, array $kinds = []) use ($status, $federal, $brackets, $gainsBrackets, $stateAndLocal, $socialSecurityRate, $medicareRate, $taxations, $qbi, $exclusions): array {
            $ordinary = 0.0;
            $gains = 0.0;
            // Wages and self-employment income, for payroll tax.
            $wages = 0.0;
            $wageShare = $taxations['w2']['payroll'];
            $selfEmployed = 0.0;

            foreach ($amounts as $taxation => $amount) {
                // Out of income, but still a wage for payroll tax.
                if ($taxation === self::PAYROLL_ONLY) {
                    $wages += $amount;

                    continue;
                }

                if (! isset($taxations[$taxation])) {
                    continue;
                }

                if ($taxations[$taxation]['schedule'] === 'capital_gains') {
                    $gains += $amount;
                } else {
                    $ordinary += $amount;
                }

                // A wage's employer pays the other half; the self-employed pay all of it.
                if ($taxations[$taxation]['payroll'] >= 1.0) {
                    $selfEmployed += $amount;
                } elseif ($taxations[$taxation]['payroll'] > 0.0) {
                    $wageShare = $taxations[$taxation]['payroll'];
                    $wages += $amount;
                }
            }

            // The wage base and the self-employment minimum are each
            // earner's own, so a spouse's pay is taxed apart.
            $wageBase = config('finance.tax.social_security_wage_base') * $index;
            $spouseWages = min($wages, $kinds['spouse_wages'] ?? 0.0);
            $spouseSelfEmployed = min($selfEmployed, $kinds['spouse_self_employed'] ?? 0.0);
            $wagePayroll = 0.0;
            $selfEmployment = 0.0;

            foreach ([[$wages - $spouseWages, $selfEmployed - $spouseSelfEmployed], [$spouseWages, $spouseSelfEmployed]] as [$earnerWages, $earnerSelfEmployed]) {
                $wagePayroll += $wageShare * ($socialSecurityRate * min($earnerWages, $wageBase) + $medicareRate * $earnerWages);

                $earnings = $earnerSelfEmployed * config('finance.tax.se_earnings_share');
                $selfEmployment += $earnings < config('finance.tax.se_minimum')
                    ? 0.0
                    : $socialSecurityRate * min($earnings, max(0.0, $wageBase - $earnerWages)) + $medicareRate * $earnings;
            }

            $seDeduction = $selfEmployment / 2;
            $adjusted = max(0.0, $ordinary - $seDeduction);

            $deduction = $federal->deduction($status, $index, $age);
            $taxableBeforeQbi = max(0.0, $adjusted + $gains - $deduction);
            // The phase-out shrinks the business income's deduction first;
            // the cap of 20% of taxable income (less gains) applies after.
            $overThreshold = $taxableBeforeQbi - $qbi['threshold'][$status] * $index;
            $applicable = $overThreshold > 0 ? max(0.0, 1 - $overThreshold / ($qbi['phase_in'][$status] * $index)) : 1.0;
            $qbiDeduction = $qbi['rate'] / 100 * min(
                $applicable * max(0.0, ($kinds['qualified_business'] ?? 0.0) - $seDeduction),
                max(0.0, $taxableBeforeQbi - $gains),
            );

            $taxableOrdinary = max(0.0, $adjusted - $deduction - $qbiDeduction);
            $taxableGains = max(0.0, $gains - max(0.0, $deduction + $qbiDeduction - $adjusted));

            $income = $this->progressive($taxableOrdinary, $brackets, $index);
            $capitalGains = $this->progressive($taxableOrdinary + $taxableGains, $gainsBrackets, $index) - $this->progressive($taxableOrdinary, $gainsBrackets, $index);
            // A state starts from federal adjusted income: half the
            // self-employment tax off, the QBI deduction not.
            $stateIncome = $adjusted + $gains;

            if ($exclusions['social_security'] ?? false) {
                $stateIncome -= $kinds['social_security'] ?? 0.0;
            }

            // A nominal figure: not raised with the tables.
            if (isset($exclusions['retirement']) && $age !== null && $age >= $exclusions['retirement']['from_age']) {
                $stateIncome -= min($kinds['retirement'] ?? 0.0, $exclusions['retirement']['amount']);
            }

            $stateLocal = $stateAndLocal(max(0.0, $stateIncome), $index);

            return [
                'income' => $income,
                'capital_gains' => $capitalGains,
                'payroll' => $wagePayroll + $selfEmployment,
                'wage_payroll' => $wagePayroll,
                'self_employment' => $selfEmployment,
                'se_deduction' => $seDeduction,
                'qbi_deduction' => $qbiDeduction,
                'taxable_ordinary' => $taxableOrdinary,
                'state_local' => $stateLocal,
                'total' => $income + $capitalGains + $wagePayroll + $selfEmployment + $stateLocal,
            ];
        };
    }

    /**
     * The tax a month on what is coming in right now: the run rate of every
     * income that is running, taken as a year, taxed, and divided back down.
     *
     * @param  Collection<int, Flow>  $flows  Leaves, as Fleet::flowLeaves() gives them.
     */
    public function monthlyRunRateTax(Collection $flows, Profile $profile): float
    {
        ['amounts' => $amounts, 'kinds' => $kinds] = self::runRateAmounts($flows, rentalLosses: $profile->rental_losses);

        return $this->flowTaxFor($profile)($amounts, 1.0, $profile->age, $kinds)['total'] / 12;
    }

    /**
     * What is coming in right now, as a year, the way flowTaxFor() takes it:
     * the taxed part of each running income by treatment, a W-2 wage less
     * its before-tax deductions, and the kinds flowTaxFor() asks after.
     *
     * A rental's rent comes in less its property's expenses, mortgage
     * interest and depreciation, and a loss comes off other income as far
     * as the profile's treatment allows (applyRentals(); `$rentalLosses`
     * names it, else the owner's profile is read). `rental_deductions` is
     * how much came off rent, `rental_loss` how much off other income, and
     * `suspended_losses` what is left to carry forward. A single year has
     * nothing carried into it.
     *
     * Given a `$year`, the run rate is taken as that year's, and each
     * income's shifts (IncomeShift) move pay into or out of it; `shifted`
     * is the taxed amount they moved in, less what they moved out.
     *
     * A one-time amount is no part of a run rate. For what a calendar year
     * actually brings in, one-time amounts included, use yearAmounts().
     *
     * @param  Collection<int, Flow>  $flows  Leaves, as Fleet::flowLeaves() gives them.
     * @return array{amounts: array<string, float>, kinds: array{social_security: float, retirement: float, qualified_business: float, spouse_wages?: float, spouse_self_employed?: float}, rental_deductions: float, rental_loss: float, suspended_losses: float, shifted: float}
     */
    public static function runRateAmounts(Collection $flows, ?int $year = null, ?string $rentalLosses = null): array
    {
        return self::amountsOf($flows, fn (Flow $flow): float => $flow->current_monthly_amount * 12, $year ?? now()->year, shiftsFor: $year, rentalLosses: $rentalLosses);
    }

    /**
     * runRateAmounts() for what one calendar year brings in, as it lands
     * (Flow::landedInYear()): a one-time amount in its year, and an income
     * that starts or stops partway through only for the months it runs.
     * Shifts into and out of the year are applied.
     *
     * @param  Collection<int, Flow>  $flows  Leaves, as Fleet::flowLeaves() gives them.
     * @return array{amounts: array<string, float>, kinds: array{social_security: float, retirement: float, qualified_business: float, spouse_wages?: float, spouse_self_employed?: float}, rental_deductions: float, rental_loss: float, suspended_losses: float, shifted: float}
     */
    public static function yearAmounts(Collection $flows, int $year, ?float $inflationRate = null, ?string $rentalLosses = null): array
    {
        return self::amountsOf($flows, fn (Flow $flow): float => $flow->landedInYear($year, $inflationRate), $year, shiftsFor: $year, rentalLosses: $rentalLosses);
    }

    /**
     * How the owner of these flows treats a rental loss
     * (fin_profiles.rental_losses), for a caller that did not say.
     *
     * @param  Collection<int, Flow>  $flows
     */
    public static function rentalLossesOf(Collection $flows): string
    {
        $userId = $flows->first()?->user_id;

        return ($userId ? Profile::query()->where('user_id', $userId)->value('rental_losses') : null) ?? 'active';
    }

    /**
     * The work of runRateAmounts() and yearAmounts(), given what each flow
     * comes to in the year.
     *
     * @param  Collection<int, Flow>  $flows
     * @param  Closure(Flow): float  $gross
     * @return array{amounts: array<string, float>, kinds: array{social_security: float, retirement: float, qualified_business: float, spouse_wages?: float, spouse_self_employed?: float}, rental_deductions: float, rental_loss: float, suspended_losses: float, shifted: float}
     */
    private static function amountsOf(Collection $flows, Closure $gross, int $year, ?int $shiftsFor, ?string $rentalLosses = null): array
    {
        $taxed = $flows->where('direction', 'income')->whereNotNull('taxation');
        $yearly = fn (Flow $flow): float => $gross($flow) * $flow->taxable_share;
        $amounts = [];
        $properties = [];

        $spouse = [];

        foreach ($taxed as $flow) {
            $parts = self::splitWages($flow->taxation, $yearly($flow), $gross($flow), $flow->pretax_shares);

            foreach ($parts as $taxation => $amount) {
                $amounts[$taxation] = ($amounts[$taxation] ?? 0.0) + $amount;
            }

            foreach (self::spousePayroll($flow->earner, $parts) as $kind => $amount) {
                $spouse[$kind] = ($spouse[$kind] ?? 0.0) + $amount;
            }

            if ($flow->is_rental) {
                $property = &$properties[$flow->property_key];
                $property['taxed'][$flow->taxation] = ($property['taxed'][$flow->taxation] ?? 0.0) + $yearly($flow);
                $property['deductions'] ??= (float) $flow->property_loans->sum(fn ($loan): float => $loan->rentalLoanDeductionsByYear($year)[$year] ?? 0.0)
                    + $flow->propertyDepreciationIn($year);
                unset($property);
            }
        }

        foreach ($flows->where('direction', 'expense') as $flow) {
            if (isset($properties[$flow->property_key]) && self::isRentalExpense($flow->category)) {
                $properties[$flow->property_key]['deductions'] += $gross($flow);
            }
        }

        $shifted = 0.0;
        $kinds = [...self::kindsOf($taxed, $yearly), ...$spouse];

        foreach ($shiftsFor === null ? [] : $taxed as $flow) {
            $pay = $flow->shiftIn($shiftsFor);
            $parts = self::shifted($flow->taxation, $pay, $flow->taxable_share, $flow->pretax_shares);

            foreach ($parts as $taxation => $amount) {
                $amounts[$taxation] = max(0.0, ($amounts[$taxation] ?? 0.0) + $amount);
                $shifted += $amount;
            }

            foreach (self::shiftedKinds($flow, $pay * $flow->taxable_share, $parts) as $kind => $amount) {
                $kinds[$kind] = max(0.0, ($kinds[$kind] ?? 0.0) + $amount);
            }
        }

        // Last, after the shifts: their floor at nothing would otherwise undo
        // a loss, and the allowance phases out on the year's income as shifted.
        $rentals = self::applyRentals($amounts, $properties, $properties === [] ? 'active' : ($rentalLosses ?? self::rentalLossesOf($taxed)));
        $amounts = $rentals['amounts'];

        return ['amounts' => $amounts, 'kinds' => $kinds, 'rental_deductions' => $rentals['deducted'], 'rental_loss' => $rentals['loss'], 'suspended_losses' => $rentals['suspended'], 'shifted' => $shifted];
    }

    /**
     * Pay an income's shifts move into a year (positive) or out of it
     * (negative), by treatment as the income is taxed: its taxed share of
     * it, a W-2 wage's before-tax deductions taken out as splitWages() does.
     *
     * @param  array{income?: float, both?: float}|null  $pretax
     * @return array<string, float>
     */
    public static function shifted(string $taxation, float $pay, float $taxableShare, ?array $pretax): array
    {
        if ($pay == 0.0) {
            return [];
        }

        $sign = $pay < 0 ? -1.0 : 1.0;

        return array_map(fn (float $amount): float => $sign * $amount, self::splitWages($taxation, abs($pay) * $taxableShare, abs($pay), $pretax));
    }

    /**
     * What an income's shift moves of each of the kinds flowTaxFor() asks
     * after, signed as the shift is: its kind (kindsOf()) by the taxed pay
     * moved, and the spouse's payroll income by the parts moved.
     *
     * @param  Flow|array<string, mixed>  $income  A flow, or an OutlookBoard row.
     * @param  array<string, float>  $parts  shifted()'s result for the pay moved.
     * @return array<string, float>
     */
    public static function shiftedKinds(Flow|array $income, float $taxedPay, array $parts): array
    {
        if ($taxedPay == 0.0) {
            return [];
        }

        return [
            ...array_filter(self::kindsOf([$income], fn (): float => $taxedPay)),
            ...self::spousePayroll(data_get($income, 'earner'), $parts),
        ];
    }

    /**
     * The spouse's part of one income's payroll-taxed amounts, as `$kinds`
     * entries for flowTaxFor(): `spouse_wages` (a wage, its traditional
     * 401(k) share included) and `spouse_self_employed`. Nothing for the
     * owner's income, or for income no payroll tax is due on.
     *
     * @param  array<string, float>  $parts  splitWages()'s result for the income.
     * @return array{spouse_wages?: float, spouse_self_employed?: float}
     */
    public static function spousePayroll(?string $earner, array $parts): array
    {
        if ($earner !== 'spouse') {
            return [];
        }

        $kinds = [];

        foreach ($parts as $taxation => $amount) {
            $payroll = $taxation === self::PAYROLL_ONLY ? 0.5 : config("finance.flow_taxations.{$taxation}.payroll", 0.0);

            if ($payroll <= 0.0) {
                continue;
            }

            $kind = $payroll >= 1.0 ? 'spouse_self_employed' : 'spouse_wages';
            $kinds[$kind] = ($kinds[$kind] ?? 0.0) + $amount;
        }

        return $kinds;
    }

    /**
     * Whether an expense of this category is set against its property's
     * rent. A debt payment is not: its principal is not deductible, and its
     * interest is worked out from the property's loans instead.
     */
    public static function isRentalExpense(?string $category): bool
    {
        return $category !== 'debt';
    }

    /**
     * What each tax treatment loses to rental properties' expenses: each
     * property's deductions (its expenses, mortgage interest and
     * depreciation) come off its
     * own taxed rent, never past nothing — a loss is not set against other
     * income here, as the passive-loss rules mostly forbid — and spread
     * over its rent's treatments by their size.
     *
     * @param  array<string, array{taxed?: array<string, float>, deductions?: float}>  $properties
     * @return array<string, float>
     */
    public static function rentalDeductions(array $properties): array
    {
        $reductions = [];

        foreach ($properties as $property) {
            $rent = array_sum($property['taxed'] ?? []);

            if ($rent <= 0) {
                continue;
            }

            $deduction = min($rent, $property['deductions'] ?? 0.0);

            foreach ($property['taxed'] as $taxation => $amount) {
                $reductions[$taxation] = ($reductions[$taxation] ?? 0.0) + $deduction * $amount / $rent;
            }
        }

        return $reductions;
    }

    /**
     * Sets rental properties against a year's taxed amounts, as a return
     * treats a rental loss:
     *
     * 1. Each property's deductions (expenses, mortgage interest,
     *    depreciation) come off its own rent, never past nothing
     *    (rentalDeductions()).
     * 2. What is left over — the properties' losses, plus `$carried`
     *    suspended from earlier years — comes off the others' remaining
     *    rent: passive losses against passive income first.
     * 3. What is still left comes off other income up to the year's
     *    allowance (rentalLossAllowance(), on the income left after steps
     *    1 and 2), taken from income taxed `income_only`, which may go
     *    below nothing as a loss does on a return.
     * 4. The rest is suspended, for the next year to carry in.
     *
     * `by_property` is what came off each property's rent by treatment, for
     * a caller that needs its share (OutlookBoard's inflation-indexed part);
     * `deducted` its total; `loss` what came off other income.
     *
     * @param  array<string, float>  $amounts
     * @param  array<string, array{taxed?: array<string, float>, deductions?: float}>  $properties
     * @return array{amounts: array<string, float>, by_property: array<string, array<string, float>>, deducted: float, loss: float, suspended: float}
     */
    public static function applyRentals(array $amounts, array $properties, string $treatment, float $carried = 0.0): array
    {
        $byProperty = [];
        $pool = $carried;
        $left = [];

        foreach ($properties as $key => $property) {
            $rent = array_sum($property['taxed'] ?? []);
            $reductions = self::rentalDeductions([$property]);
            $byProperty[$key] = $reductions;

            if ($rent <= 0) {
                continue;
            }

            $pool += max(0.0, ($property['deductions'] ?? 0.0) - $rent);

            foreach ($property['taxed'] as $taxation => $amount) {
                $left[$key][$taxation] = $amount - ($reductions[$taxation] ?? 0.0);
            }
        }

        // Losses against the rent the other properties have left.
        $remaining = array_sum(array_map(array_sum(...), $left));
        $netted = min($pool, $remaining);

        if ($netted > 0) {
            foreach ($left as $key => $taxations) {
                foreach ($taxations as $taxation => $amount) {
                    $byProperty[$key][$taxation] = ($byProperty[$key][$taxation] ?? 0.0) + $netted * $amount / $remaining;
                }
            }

            $pool -= $netted;
        }

        $deducted = 0.0;

        foreach ($byProperty as $reductions) {
            foreach ($reductions as $taxation => $reduction) {
                $amounts[$taxation] = max(0.0, ($amounts[$taxation] ?? 0.0) - $reduction);
                $deducted += $reduction;
            }
        }

        $loss = 0.0;

        if ($pool > 0) {
            $income = array_sum(array_diff_key($amounts, [self::PAYROLL_ONLY => true]));
            $loss = min($pool, self::rentalLossAllowance($treatment, $income));
            $amounts['income_only'] = ($amounts['income_only'] ?? 0.0) - $loss;
        }

        return ['amounts' => $amounts, 'by_property' => $byProperty, 'deducted' => $deducted, 'loss' => $loss, 'suspended' => $pool - $loss];
    }

    /**
     * How much of a rental loss may come off other income in a year, by the
     * profile's treatment (config finance.real_estate.loss_treatments): all
     * of it for a real estate professional, none for a passive investor,
     * and the special allowance for an actively managed rental, phased out
     * on `$income` (modified AGI, roughly). Not indexed, by law.
     */
    public static function rentalLossAllowance(string $treatment, float $income): float
    {
        $rule = config('finance.real_estate.passive_loss');

        return match ($treatment) {
            'professional' => PHP_FLOAT_MAX,
            'passive' => 0.0,
            default => max(0.0, $rule['allowance'] - $rule['phase_out_rate'] / 100 * max(0.0, $income - $rule['phase_out_from'])),
        };
    }

    /**
     * One income's taxed amount by treatment, a W-2 wage's before-tax
     * deductions taken out first: what skips income tax only moves to
     * PAYROLL_ONLY, what skips both leaves altogether. Anything else, or a
     * wage with none, is its treatment and amount as given.
     *
     * @param  float  $gross  What the shares are of: the income before any of it is set aside.
     * @param  array{income?: float, both?: float}|null  $shares  Flow::pretax_shares.
     * @return array<string, float>
     */
    public static function splitWages(string $taxation, float $taxed, float $gross, ?array $shares): array
    {
        $incomeOnly = $gross * ($shares['income'] ?? 0.0);
        $both = $gross * ($shares['both'] ?? 0.0);

        if ($taxation !== 'w2' || $incomeOnly + $both <= 0.0) {
            return [$taxation => $taxed];
        }

        $both = min($both, $taxed);
        $incomeOnly = min($incomeOnly, $taxed - $both);

        return ['w2' => $taxed - $both - $incomeOnly, self::PAYROLL_ONLY => $incomeOnly];
    }

    /**
     * How much of some taxed incomes is of the kinds flowTaxFor()'s `$kinds`
     * asks after: Social Security and pensions, which a state may exclude,
     * and qualified business income, for the QBI deduction.
     *
     * @param  iterable<Flow|array<string, mixed>>  $incomes  Flows, or OutlookBoard rows.
     * @param  Closure(mixed): float  $taxedAmount  What one of them comes to, taxed part only.
     * @return array{social_security: float, retirement: float, qualified_business: float}
     */
    public static function kindsOf(iterable $incomes, Closure $taxedAmount): array
    {
        $kinds = ['social_security' => 0.0, 'retirement' => 0.0, 'qualified_business' => 0.0];

        foreach ($incomes as $income) {
            $category = data_get($income, 'category');
            $kind = match (true) {
                $category === 'social_security' => 'social_security',
                $category === 'pension' => 'retirement',
                (bool) config("finance.flow_categories.income.{$category}.qualified_business", false) => 'qualified_business',
                default => null,
            };

            if ($kind !== null) {
                $kinds[$kind] += $taxedAmount($income);
            }
        }

        return $kinds;
    }

    /**
     * The long-term capital gains brackets a profile is taxed on: its own
     * when it has set them, otherwise the built-in ones for its filing status.
     *
     * @return list<array{0: int|float, 1: int|float|null}>
     */
    public function capitalGainsBrackets(Profile $profile): array
    {
        if ($profile->ltcg_brackets !== null) {
            return $this->pairs($profile->ltcg_brackets);
        }

        return config("finance.tax.capital_gains_brackets.{$profile->filing_status}") ?? config('finance.tax.capital_gains_brackets.single');
    }

    /**
     * Everything owed on a year's ordinary income: federal, state and local.
     */
    public function totalTax(float $grossIncome, Profile $profile, float $index = 1.0): float
    {
        return $this->totalTaxFor($profile)($grossIncome, $index);
    }

    /**
     * Tax on a taxable income under a progressive table: each slice of income
     * at its own bracket's rate.
     *
     * @param  list<array{0: int|float, 1: int|float|null}>  $brackets  [rate %, ceiling], null on the open top bracket.
     */
    public function progressive(float $taxable, array $brackets, float $index = 1.0): float
    {
        $tax = 0.0;
        $floor = 0.0;

        foreach ($brackets as [$rate, $ceiling]) {
            $ceiling = $ceiling === null ? INF : $ceiling * $index;

            if ($taxable <= $floor) {
                break;
            }

            $tax += (min($taxable, $ceiling) - $floor) * $rate / 100;
            $floor = $ceiling;
        }

        return $tax;
    }

    /**
     * A profile's saved `{rate, up_to}` brackets as the [rate, ceiling] pairs
     * progressive() reads.
     *
     * @param  list<array{rate: int|float, up_to: int|float|null}>|null  $brackets
     * @return list<array{0: float, 1: float|null}>
     */
    private function pairs(?array $brackets): array
    {
        return array_map(
            fn (array $bracket): array => [(float) $bracket['rate'], $bracket['up_to'] === null ? null : (float) $bracket['up_to']],
            $brackets ?? [],
        );
    }

    /**
     * The rate the next dollar of income would be taxed at.
     */
    public function marginalRate(float $grossIncome, string $status, float $index = 1.0, ?int $age = null): float
    {
        $taxable = $grossIncome - $this->deduction($status, $index, $age);

        if ($taxable < 0) {
            return 0.0;
        }

        foreach ($this->brackets($status) as [$rate, $ceiling]) {
            if ($ceiling === null || $taxable < $ceiling * $index) {
                return (float) $rate;
            }
        }

        return 0.0;
    }

    /**
     * The gross income at which the bracket taxed at $rate tops out — the
     * deduction included, so it compares directly with a gross figure. Null
     * for a rate that is not on the table, or for the open top bracket.
     *
     * Paired with marginalRate(), this answers "how much more income fits in
     * the bracket I am already in": grossCeiling(marginalRate($income)).
     */
    public function grossCeiling(float $rate, string $status, float $index = 1.0, ?int $age = null): ?float
    {
        // The 0% "bracket" is the standard deduction: income inside it is
        // not taxed, and it tops out where the first real bracket begins.
        if ($rate === 0.0) {
            return $this->deduction($status, $index, $age);
        }

        foreach ($this->brackets($status) as [$bracketRate, $ceiling]) {
            if ((float) $bracketRate === $rate && $ceiling !== null) {
                return $ceiling * $index + $this->deduction($status, $index, $age);
            }
        }

        return null;
    }

    /**
     * The standard deduction, plus the additional one for the aged when an
     * age of 65 or more is given.
     */
    public function deduction(string $status, float $index = 1.0, ?int $age = null): float
    {
        $table = $this->table($status);
        $additional = $age !== null && $age >= $table['additional_age'] ? $table['additional_deduction'] : 0.0;

        return ($table['deduction'] + $additional) * $index;
    }

    /**
     * @return list<array{0: int|float, 1: int|float|null}>
     */
    public function brackets(string $status): array
    {
        return $this->table($status)['brackets'];
    }

    /**
     * The federal table for a filing status, read from config once per
     * instance. An unknown status gets the single filer's. The deduction is
     * the profile's own on an instance from forProfile() that has one.
     *
     * Everything deduction() reads is kept here too: it is called for every
     * tax worked out, hundreds of times in one simulated plan.
     *
     * @return array{deduction: float, additional_deduction: float, additional_age: int, brackets: list<array{0: int|float, 1: int|float|null}>}
     */
    private function table(string $status): array
    {
        return $this->tables[$status] ??= [
            'deduction' => $this->deduction ?? (float) config("finance.tax.standard_deduction.{$status}", config('finance.tax.standard_deduction.single')),
            'additional_deduction' => (float) config("finance.tax.additional_deduction.{$status}", config('finance.tax.additional_deduction.single')),
            'additional_age' => (int) config('finance.tax.additional_deduction.age'),
            'brackets' => config("finance.tax.brackets.{$status}") ?? config('finance.tax.brackets.single'),
        ];
    }
}
