<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ConnectBankRequest;
use App\Http\Requests\Finance\MatchPlaidAccountsRequest;
use App\Models\Finance\PlaidItem;
use App\Services\Finance\PlaidConnections;
use App\Services\Finance\PlaidConnectionsBoard;
use App\Services\Finance\PlaidException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Banks connected through Plaid, and matching their accounts to the fleet's.
 * Their balances fill in the quick balance update on Month at a Glance;
 * nothing here sets a holding's balance. Never for the guest (RefuseGuest).
 */
class PlaidConnectionController extends Controller
{
    public function index(Request $request, PlaidConnectionsBoard $board): Response
    {
        return Inertia::render('Connections', $board->for($request->user()));
    }

    /**
     * A token for Plaid's Link, fetched as the user opens it (it lasts four
     * hours, half an hour for an item): to connect a bank, or with an item,
     * to sign in to it again.
     */
    public function linkToken(Request $request, PlaidConnections $connections, ?PlaidItem $item = null): JsonResponse
    {
        abort_if($item !== null && ! $item->isOwnedBy($request->user()), 404);
        abort_unless($connections->managesItems(), 403, 'Banks are connected on the main site, not here.');

        try {
            return response()->json(['link_token' => $connections->linkToken($request->user(), $item)]);
        } catch (PlaidException $e) {
            report($e);

            return response()->json(['message' => $e->displayMessage ?? 'Plaid could not be reached. Try again in a moment.'], 502);
        }
    }

    public function store(ConnectBankRequest $request, PlaidConnections $connections): RedirectResponse
    {
        abort_unless($connections->managesItems(), 403, 'Banks are connected on the main site, not here.');

        try {
            $item = $connections->connect($request->user(), $request->validated('public_token'));
        } catch (PlaidException $e) {
            report($e);

            return back(fallback: route('finance.connections'))->with('error', $e->displayMessage ?? 'The bank could not be connected. Try again in a moment.');
        }

        return to_route('finance.connections')->with('success', "{$item->institution_name} connected. Match its accounts to yours below.");
    }

    public function refresh(Request $request, PlaidItem $item, PlaidConnections $connections): RedirectResponse
    {
        abort_unless($item->isOwnedBy($request->user()), 404);

        if (! $connections->refresh($item)) {
            $remedy = $connections->managesItems() ? 'press Reconnect' : 'reconnect it on the main site, then refresh here';

            return back(fallback: route('finance.connections'))->with('error', $item->needs_login
                ? "{$item->institution_name} wants you to sign in again: {$remedy}."
                : "{$item->institution_name} could not be refreshed ({$item->error_code}). Try again later.");
        }

        return back(fallback: route('finance.connections'))->with('success', "{$item->institution_name} refreshed.");
    }

    public function match(MatchPlaidAccountsRequest $request, PlaidConnections $connections): RedirectResponse
    {
        $connections->match($request->user(), $request->matches());

        return back(fallback: route('finance.connections'))->with('success', 'Matches saved.');
    }

    public function destroy(Request $request, PlaidItem $item, PlaidConnections $connections): RedirectResponse
    {
        abort_unless($item->isOwnedBy($request->user()), 404);

        try {
            $connections->remove($item);
        } catch (PlaidException $e) {
            report($e);

            return back(fallback: route('finance.connections'))->with('error', "Plaid would not disconnect {$item->institution_name}. Try again in a moment.");
        }

        return back(fallback: route('finance.connections'))->with('success', "{$item->institution_name} disconnected.");
    }
}
