<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveHoldingRequest;
use App\Http\Requests\Finance\UpdateBalancesRequest;
use App\Models\Finance\Holding;
use App\Services\Finance\BalanceRecorder;
use App\Services\Finance\Fleet;
use App\Services\Finance\HoldingBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The fleet itself: every asset and liability, and the page for one of them.
 */
class FleetController extends Controller
{
    public function index(Request $request, Fleet $fleet): Response
    {
        $holdings = $fleet->holdings($request->user());
        // A flotilla's holdings are listed with it, not on their own.
        $standalone = $holdings->whereNull('flotilla_id');

        return Inertia::render('Fleet', [
            'assets' => $standalone->where('side', 'asset')->map->props->values(),
            'liabilities' => $standalone->where('side', 'liability')->map->props->values(),
            'flotillas' => $fleet->flotillas($request->user(), $holdings, $fleet->flows($request->user()))->map->props->values(),
            'totals' => $fleet->totals($holdings),
            'breakdown' => $fleet->netWorthBreakdown($holdings),
            'credit' => $fleet->credit($holdings),
            // The accounts inside each compound holding, by its id, for the
            // quick balance update: their balances are the ones to change.
            'accounts_inside' => $holdings->filter->is_compound
                ->mapWithKeys(fn (Holding $holding): array => [$holding->id => $holding->children->sortByDesc->value->map->props->values()]),
        ]);
    }

    /**
     * The quick balance update: many balances at once, as a month's
     * statements come in.
     */
    public function updateBalances(UpdateBalancesRequest $request, BalanceRecorder $recorder): RedirectResponse
    {
        $count = $recorder->record($request->user(), $request->balances())['changed'];

        return to_route('finance.fleet')->with('success', $count === 1 ? '1 balance updated.' : "{$count} balances updated.");
    }

    public function show(Request $request, Holding $holding, HoldingBoard $board): Response
    {
        abort_unless($holding->isOwnedBy($request->user()), 404);

        return Inertia::render('Holding', $board->for($request->user(), $holding));
    }

    public function store(SaveHoldingRequest $request): RedirectResponse
    {
        $holding = Holding::query()->create([...$request->holdingAttributes(), 'user_id' => $request->user()->id]);

        // An account added inside another lands back on the outer one, and a
        // loan added to a flotilla on the flotilla: the page it was added
        // from, and where it is now listed.
        if ($holding->flotilla_id) {
            return to_route('finance.flotillas.show', $holding->flotilla_id)->with('success', "{$holding->name} added.");
        }

        return to_route('finance.fleet.show', $holding->parent_id ?? $holding)->with('success', "{$holding->name} added to your fleet.");
    }

    public function update(SaveHoldingRequest $request, Holding $holding): RedirectResponse
    {
        abort_unless($holding->isOwnedBy($request->user()), 404);

        $holding->update($request->holdingAttributes());

        return back(fallback: route('finance.fleet'))->with('success', "{$holding->name} updated.");
    }

    public function destroy(Request $request, Holding $holding): RedirectResponse
    {
        abort_unless($holding->isOwnedBy($request->user()), 404);

        $parentId = $holding->parent_id;
        $flotillaId = $holding->flotilla_id;

        $holding->delete();

        $back = match (true) {
            $parentId !== null => to_route('finance.fleet.show', $parentId),
            $flotillaId !== null => to_route('finance.flotillas.show', $flotillaId),
            default => to_route('finance.fleet'),
        };

        return $back->with('success', "{$holding->name} removed, along with everything inside it.");
    }
}
