<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveOutlookRequest;
use App\Models\Finance\Outlook;
use App\Services\Finance\OutlookBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Outlooks & outlooks: named sets of assumptions about how each income
 * and expense moves from here to the end of the plan.
 */
class OutlookController extends Controller
{
    public function index(Request $request, OutlookBoard $board): Response
    {
        return Inertia::render('Outlooks', $board->listFor($request->user()));
    }

    public function store(SaveOutlookRequest $request): RedirectResponse
    {
        $outlook = Outlook::query()->create([...$request->validated(), 'user_id' => $request->user()->id]);

        // Straight into it: an outlook is made in order to be adjusted.
        return to_route('finance.outlooks.show', $outlook)->with('success', "{$outlook->name} added. Open an income or an expense to set how it moves.");
    }

    public function show(Request $request, Outlook $outlook, OutlookBoard $board): Response
    {
        abort_unless($outlook->isOwnedBy($request->user()), 404);

        return Inertia::render('Outlook', $board->for($request->user(), $outlook));
    }

    public function update(SaveOutlookRequest $request, Outlook $outlook): RedirectResponse
    {
        abort_unless($outlook->isOwnedBy($request->user()), 404);

        $outlook->update($request->validated());

        return back(fallback: route('finance.outlooks'))->with('success', "{$outlook->name} updated.");
    }

    /**
     * A copy with every rate and pinned year carried over, as the starting
     * point for a variation.
     */
    public function duplicate(Request $request, Outlook $outlook): RedirectResponse
    {
        abort_unless($outlook->isOwnedBy($request->user()), 404);

        $copy = $outlook->duplicate();

        return to_route('finance.outlooks.show', $copy)->with('success', "{$copy->name} made from {$outlook->name}.");
    }

    public function destroy(Request $request, Outlook $outlook): RedirectResponse
    {
        abort_unless($outlook->isOwnedBy($request->user()), 404);

        $outlook->delete();

        return to_route('finance.outlooks')->with('success', "{$outlook->name} removed.");
    }
}
