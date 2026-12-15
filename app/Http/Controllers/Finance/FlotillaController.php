<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveFlotillaRequest;
use App\Models\Finance\Flotilla;
use App\Services\Finance\FlotillaBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Flotillas: an asset, the loans against it and what it earns and costs,
 * under one name.
 */
class FlotillaController extends Controller
{
    public function show(Request $request, Flotilla $flotilla, FlotillaBoard $board): Response
    {
        abort_unless($flotilla->isOwnedBy($request->user()), 404);

        return Inertia::render('Flotilla', $board->for($flotilla));
    }

    public function store(SaveFlotillaRequest $request): RedirectResponse
    {
        $flotilla = Flotilla::launch($request->user(), $request->flotillaAttributes(), $request->assetAttributes(), $request->loanAttributes());

        return to_route('finance.flotillas.show', $flotilla)->with('success', "{$flotilla->name} added to your fleet.");
    }

    public function update(SaveFlotillaRequest $request, Flotilla $flotilla): RedirectResponse
    {
        abort_unless($flotilla->isOwnedBy($request->user()), 404);

        $flotilla->revise($request->flotillaAttributes());

        return back(fallback: route('finance.flotillas.show', $flotilla))->with('success', "{$flotilla->name} updated.");
    }

    /**
     * Removes the flotilla, keeping what was in it as holdings of their own
     * (`ungroup`) or removing that too (`delete`), as the page asked.
     */
    public function destroy(Request $request, Flotilla $flotilla): RedirectResponse
    {
        abort_unless($flotilla->isOwnedBy($request->user()), 404);

        $keep = $request->validate(['members' => ['required', Rule::in(['ungroup', 'delete'])]])['members'] === 'ungroup';

        if ($keep) {
            $flotilla->ungroup();

            return to_route('finance.fleet')->with('success', "{$flotilla->name} ungrouped. Its property, loans, income and expenses are still in your fleet.");
        }

        $flotilla->scuttle();

        return to_route('finance.fleet')->with('success', "{$flotilla->name} removed, along with everything in it.");
    }
}
