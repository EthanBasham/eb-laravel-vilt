<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Holding;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Profile;
use App\Models\User;

/**
 * A retirement account's or HSA's page: what goes into it a month, whose
 * money it is, and how much of the year's IRS limit that uses, this year and
 * next.
 *
 * What is planned is today's monthly contribution for twelve months: what
 * was really put in through the year is not recorded. The limit is one
 * owner's, shared by their accounts of the kind, or for family HSA coverage
 * the household's, as in the account projectors. An account's owner is whose
 * paycheck pays into it; with none it is taken to be the user's own.
 */
class ContributionBoard
{
    public function __construct(
        private Fleet $fleet,
        private ContributionLimits $limits,
    ) {}

    /** Whether a holding has this page: one that stands on its own, not an account inside another. */
    public function appliesTo(Holding $holding): bool
    {
        return in_array($holding->type, ['retirement', 'hsa'], true) && $holding->parent_id === null;
    }

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, Holding $account): array
    {
        $profile = Profile::for($user);
        $holdings = $this->fleet->holdings($user, $profile);
        $lines = $this->lines($user);
        $employer = $this->employerPaid($account, $lines);

        return [
            'own' => round($account->contribution - $employer, 2),
            'employer' => round($employer, 2),
            'total' => round($account->contribution, 2),
            'limit' => $this->limit($account, $holdings, $lines, $profile),
        ];
    }

    /**
     * The limit it counts against and what is planned toward it, this year
     * and next, by every account sharing it. Null for a plan whose limit is
     * not known here, such as a SEP IRA.
     *
     * @param  Collection<int, Holding>  $holdings
     * @param  Collection<int, PaycheckLine>  $lines
     * @return array<string, mixed>|null
     */
    private function limit(Holding $account, Collection $holdings, Collection $lines, Profile $profile): ?array
    {
        $tools = collect(config('finance.account_projectors'));
        $key = $tools->search(fn (array $tool): bool => $this->isIn($tool, $account));

        if ($key === false) {
            return null;
        }

        $tool = $tools[$key];
        $hasSpouse = $profile->spouse_birth_date !== null;
        // An HSA's limit follows its coverage, taken as the projector starts with it.
        $isFamily = is_array($tool['limits']) && $hasSpouse;
        $kind = is_array($tool['limits']) ? $tool['limits'][$isFamily ? 'family' : 'self'] : $tool['limits'];

        $owner = $this->ownerOf($account, $lines);
        $sharing = $holdings->filter(fn (Holding $holding): bool => $this->isIn($tool, $holding) && ($isFamily || $this->ownerOf($holding, $lines) === $owner));
        $planned = $sharing->map(fn (Holding $holding): array => [
            'id' => $holding->id,
            'name' => $holding->name,
            'amount' => round(($holding->contribution - ($tool['counts_employer'] ? 0.0 : $this->employerPaid($holding, $lines))) * 12, 2),
        ])->values();
        $total = (float) $planned->sum('amount');

        $born = ['self' => $profile->birth_year, 'spouse' => $profile->spouse_birth_date?->year ?? $profile->birth_year];
        $owners = $isFamily ? $sharing->map(fn (Holding $holding): string => $this->ownerOf($holding, $lines))->unique()->values()->all() : [$owner];

        return [
            'tool' => $key,
            'accounts' => $tool['accounts'],
            'is_family' => $isFamily,
            'counts_employer' => $tool['counts_employer'],
            // The others that share it and take something.
            'others' => $planned->where('id', '!=', $account->id)->where('amount', '>', 0)->values()->all(),
            // Married, with an account no paycheck says the owner of.
            'is_owner_assumed' => $hasSpouse && ! $isFamily && $sharing->contains(fn (Holding $holding): bool => $this->linesInto($holding, $lines)->isEmpty()),
            'years' => collect([now()->year, now()->year + 1])->map(function (int $year) use ($kind, $owners, $born, $total): array {
                $limit = $this->limits->for($kind, $year, array_map(fn (string $owner): int => $year - $born[$owner], $owners));
                $room = $limit['total'] - $total;
                $monthsLeft = $year === now()->year ? 12 - now()->month : 12;

                return [
                    'year' => $year,
                    'limit' => round($limit['total'], 2),
                    'catch_up' => round($limit['catch_up'], 2),
                    'is_projected' => $year > $this->limits->latestKnownYear($kind),
                    'planned' => round($total, 2),
                    'room' => round($room, 2),
                    // What more a month would use the room up by the year's end.
                    'months_left' => $monthsLeft,
                    'monthly_to_fill' => $room > 0 && $monthsLeft > 0 ? round($room / $monthsLeft, 2) : null,
                ];
            })->all(),
        ];
    }

    /** @param  array<string, mixed>  $tool */
    private function isIn(array $tool, Holding $holding): bool
    {
        return $holding->type === $tool['type'] && ($tool['plans'] === null || in_array($holding->plan_type, $tool['plans'], true));
    }

    /**
     * Every paycheck line paid into an account.
     *
     * @return Collection<int, PaycheckLine>
     */
    private function lines(User $user): Collection
    {
        return PaycheckLine::query()->onlyOwnedBy($user)->whereNotNull('account_id')->with('flow.paycheckLines')->get();
    }

    /**
     * Those paid into it, or into an account inside it.
     *
     * @param  Collection<int, PaycheckLine>  $lines
     * @return Collection<int, PaycheckLine>
     */
    private function linesInto(Holding $holding, Collection $lines): Collection
    {
        return $lines->whereIn('account_id', [$holding->id, ...$holding->children->pluck('id')]);
    }

    /**
     * What an employer puts in a month.
     *
     * @param  Collection<int, PaycheckLine>  $lines
     */
    private function employerPaid(Holding $holding, Collection $lines): float
    {
        return (float) $this->linesInto($holding, $lines)->where('section', 'benefit')->sum->current_monthly_amount;
    }

    /**
     * Whose account it is: `self` or `spouse`.
     *
     * @param  Collection<int, PaycheckLine>  $lines
     */
    private function ownerOf(Holding $holding, Collection $lines): string
    {
        return $this->linesInto($holding, $lines)->first()?->flow->earner === 'spouse' ? 'spouse' : 'self';
    }
}
