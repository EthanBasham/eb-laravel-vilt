<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use App\Models\Finance\Armada;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Services\Finance\CardBoard;
use App\Services\Finance\Fleet;
use Inertia\Middleware;

/**
 * Inertia for the Financial Fleet route group (/finance) only.
 *
 * A second middleware rather than a branch inside HandleInertiaRequests: that
 * one renders into the World of Tanks root view and shares that sub-project's
 * props (its bookmarks, its linked account), none of which belongs on a
 * finance page. Each island gets its own root view and its own shared data,
 * and removing one is deleting a file rather than untangling a conditional.
 */
class HandleFinanceInertiaRequests extends Middleware
{
    /**
     * The root template loaded on the first page visit.
     */
    protected $rootView = 'finance';

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        // Read once, by whichever of the props below asks first.
        $profile = null;
        $profileOf = function () use ($user, &$profile): Profile {
            return $profile ??= Profile::for($user);
        };

        return [
            ...parent::share($request),
            'auth' => [
                // The guest sign-in is shared, so what reaches outside the app (Plaid) is hidden from it.
                'user' => $user ? ['name' => $user->name, 'email' => $user->email, 'is_guest' => $user->email === config('guest.username')] : null,
            ],
            /*
             * The fixed lists every form on the site picks from, straight out
             * of config so the selects and the validation rules cannot
             * disagree. Static, so it costs nothing to send on each visit.
             */
            'lists' => [
                'holding_types' => config('finance.holding_types'),
                'flotilla_kinds' => config('finance.flotilla_kinds'),
                'real_estate' => config('finance.real_estate'),
                'retirement_plans' => config('finance.retirement_plans'),
                'retirement_tax_types' => config('finance.retirement_tax_types'),
                'position_classes' => config('finance.position_classes'),
                'flow_categories' => config('finance.flow_categories'),
                'flow_taxations' => config('finance.flow_taxations'),
                'frequencies' => config('finance.frequencies'),
                'filing_statuses' => config('finance.tax.filing_statuses'),
                'transfer_kinds' => config('finance.transfer_kinds'),
                'card_reward_periods' => config('finance.card_reward_periods'),
            ],
            /*
             * The user's own lists, which the flow, holding and transfer
             * forms pick from wherever they are opened: their armadas, the
             * accounts money can land in or leave — every asset that carries
             * a balance of its own — and their incomes. Closures, so a partial reload
             * that does not ask for them does not pay for them.
             */
            'armadas' => fn () => $user ? Armada::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name', 'is_default'])->values() : [],
            'accounts' => fn () => $user ? app(Fleet::class)->leaves(app(Fleet::class)->holdings($user, $profileOf()))
                ->map(fn (Holding $holding): array => ['id' => $holding->id, 'name' => $holding->full_name, 'side' => $holding->side, 'holds_cash' => $holding->holds_cash])->values() : [],
            // The credit cards an expense can be charged to, with their base
            // cashback and bonus categories for the flow form to offer.
            'cards' => fn () => $user ? app(CardBoard::class)->cards($user)
                ->map(fn (Holding $card): array => [
                    'id' => $card->id,
                    'name' => $card->full_name,
                    'cashback_rate' => $card->cashback_rate,
                    'rewards' => $card->cardRewards->map->only(['id', 'name', 'rate', 'flow_category'])->values(),
                ])->values() : [],
            // The income buckets a one-time income can be put in, with the
            // category and tax each sets for its incomes, if it does.
            'income_buckets' => fn () => $user ? Flow::query()->onlyOwnedBy($user)->onlyIncome()->onlyTopLevel()->whereIn('category', $this->bucketCategories())->orderBy('name')
                ->get(['id', 'name', 'item_category', 'item_taxation', 'item_taxed_portion'])->map->only(['id', 'name', 'item_category', 'item_taxation', 'item_taxed_portion'])->values() : [],
            // The incomes an expense can be a percentage of.
            'incomes' => fn () => $user ? Flow::query()->onlyOwnedBy($user)->onlyIncome()->whereNotIn('category', $this->bucketCategories())->inDefaultOrder()->get(['id', 'name'])->map->only(['id', 'name'])->values() : [],
            // The profile's inflation rate: what the flow form shows an
            // inflation-adjusted income or expense rising by.
            'inflation_rate' => fn () => $user ? $profileOf()->inflation_rate : null,
            // Whether the profile has a spouse: the flow form then asks whose
            // a wage is, for their Social Security records.
            'has_spouse' => fn () => $user ? $profileOf()->spouse_birth_date !== null : false,
            // The profile's market return: what the holding form shows an
            // account that follows the market growing at.
            'market_return_rate' => fn () => $user ? $profileOf()->market_return_rate : null,
            // Bank transactions still to review, counted on the side menu.
            'unreviewed_transactions' => fn () => $user && $user->email !== config('guest.username')
                ? BankTransaction::query()->onlyOwnedBy($user)->where('status', 'unreviewed')->whereNull('removed_at')->count() : 0,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                // The id of a strategy just copied, for its page to open.
                'copied' => fn () => $request->session()->get('copied'),
            ],
        ];
    }

    /**
     * The income categories that are buckets.
     *
     * @return list<string>
     */
    private function bucketCategories(): array
    {
        return collect(config('finance.flow_categories.income'))->filter(fn (array $category): bool => $category['itemized'] ?? false)->keys()->all();
    }
}
