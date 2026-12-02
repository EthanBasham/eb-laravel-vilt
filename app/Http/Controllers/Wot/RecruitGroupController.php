<?php

namespace App\Http\Controllers\Wot;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Wot\SaveRecruitGroupRequest;
use App\Models\WotRecruitGroup;

/**
 * The named groups on the Recruits tab.
 *
 * Moving a recruit into a group is an edit of the recruit — see
 * RecruitController — so this only makes, renames and removes groups. Another
 * account's group answers 404, as everywhere else on the Crews page.
 */
class RecruitGroupController extends Controller
{
    public function store(SaveRecruitGroupRequest $request): RedirectResponse
    {
        $account = $request->user()->wotAccount;

        abort_unless($account, 404);

        $account->recruitGroups()->create($request->validated());

        return back(fallback: route('wot.crews'));
    }

    public function update(SaveRecruitGroupRequest $request, WotRecruitGroup $group): RedirectResponse
    {
        abort_unless($group->wot_account_id === $request->user()->wotAccount?->id, 404);

        $group->update($request->validated());

        return back(fallback: route('wot.crews'));
    }

    /**
     * Removes the group. Its recruits stay, ungrouped — the foreign key nulls
     * on delete.
     */
    public function destroy(Request $request, WotRecruitGroup $group): RedirectResponse
    {
        abort_unless($group->wot_account_id === $request->user()->wotAccount?->id, 404);

        $group->delete();

        return back(fallback: route('wot.crews'));
    }
}
