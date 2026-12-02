<?php

namespace App\Http\Controllers\Wot;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Wot\SaveRecruitRequest;
use App\Models\WotRecruit;

/**
 * The Recruits tab of the Crews page: one row per recruit in the barracks.
 *
 * The page itself is CrewController::index, which this redirects back to. A
 * recruit belonging to another account answers 404 rather than 403, as the
 * Battle Pass roster does: it is not something this user should be able to
 * confirm the existence of.
 */
class RecruitController extends Controller
{
    public function store(SaveRecruitRequest $request): RedirectResponse
    {
        $account = $request->user()->wotAccount;

        abort_unless($account, 404);

        $account->recruits()->create($request->validated());

        return back(fallback: route('wot.crews'));
    }

    /**
     * Edits one recruit. Fields arrive one at a time — the row saves as each
     * control is left — so only what was sent is written.
     */
    public function update(SaveRecruitRequest $request, WotRecruit $recruit): RedirectResponse
    {
        abort_unless($recruit->wot_account_id === $request->user()->wotAccount?->id, 404);

        $recruit->update($request->validated());

        return back(fallback: route('wot.crews'));
    }

    public function destroy(Request $request, WotRecruit $recruit): RedirectResponse
    {
        abort_unless($recruit->wot_account_id === $request->user()->wotAccount?->id, 404);

        $recruit->delete();

        return back(fallback: route('wot.crews'));
    }
}
