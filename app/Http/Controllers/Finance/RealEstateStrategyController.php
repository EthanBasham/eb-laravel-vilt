<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveRealEstateStrategyRequest;
use App\Models\Finance\RealEstateStrategy;

/**
 * The strategies the Real Estate Strategizer compares. Ordinary CRUD, held
 * to a few at once so the comparison stays readable: the figures are
 * worked out when the page is rendered, by RealEstateStrategizerBoard.
 */
class RealEstateStrategyController extends Controller
{
    public function store(SaveRealEstateStrategyRequest $request): RedirectResponse
    {
        if (! RealEstateStrategy::hasRoomFor($request->user())) {
            return back(fallback: route('finance.real-estate'))->with('error', RealEstateStrategy::fullMessage());
        }

        $strategy = RealEstateStrategy::query()->create([...$request->strategyAttributes(), 'user_id' => $request->user()->id]);

        return back(fallback: route('finance.real-estate'))->with('success', "{$strategy->name} added.");
    }

    /** The starters, so there is something to compare before anything has been decided. */
    public function storeStarters(Request $request): RedirectResponse
    {
        if (! RealEstateStrategy::hasRoomFor($request->user(), count(config('finance.real_estate_strategizer.starters')))) {
            return back(fallback: route('finance.real-estate'))->with('error', RealEstateStrategy::fullMessage());
        }

        RealEstateStrategy::createStarters($request->user());

        return back(fallback: route('finance.real-estate'))->with('success', 'Two strategies added: cash only, and a quarter down. Edit either, or copy one to try a variation.');
    }

    public function update(SaveRealEstateStrategyRequest $request, RealEstateStrategy $strategy): RedirectResponse
    {
        abort_unless($strategy->isOwnedBy($request->user()), 404);

        $strategy->update($request->strategyAttributes());

        return back(fallback: route('finance.real-estate'))->with('success', "{$strategy->name} updated.");
    }

    public function duplicate(Request $request, RealEstateStrategy $strategy): RedirectResponse
    {
        abort_unless($strategy->isOwnedBy($request->user()), 404);

        if (! RealEstateStrategy::hasRoomFor($request->user())) {
            return back(fallback: route('finance.real-estate'))->with('error', RealEstateStrategy::fullMessage());
        }

        $copy = $strategy->duplicate();

        return back(fallback: route('finance.real-estate'))->with('success', "{$copy->name} made from {$strategy->name}.");
    }

    public function destroy(Request $request, RealEstateStrategy $strategy): RedirectResponse
    {
        abort_unless($strategy->isOwnedBy($request->user()), 404);

        $strategy->delete();

        return back(fallback: route('finance.real-estate'))->with('success', "{$strategy->name} removed.");
    }
}
