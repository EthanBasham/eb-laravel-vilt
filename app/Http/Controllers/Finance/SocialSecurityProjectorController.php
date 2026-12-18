<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ApplyProjectedBenefitsRequest;
use App\Http\Requests\Finance\SaveSocialSecurityEarningsRequest;
use App\Models\Finance\Profile;
use App\Models\Finance\SocialSecurityEarning;
use App\Services\Finance\SocialSecurityProjectorBoard;

/**
 * The Social Security projector's writes: a person's past earnings, and the
 * benefits it projects sent on to the Retirement Strategizer. The page
 * itself is a projector tab (ProjectorController).
 */
class SocialSecurityProjectorController extends Controller
{
    public function updateEarnings(SaveSocialSecurityEarningsRequest $request): RedirectResponse
    {
        SocialSecurityEarning::replaceFor($request->user(), $request->validated('person'), $request->validated('earnings'));

        return back(fallback: route('finance.projectors', 'social-security'))->with('success', 'Earnings record saved.');
    }

    /**
     * Each person's projected full benefit, in today's dollars, saved as the
     * benefit the Strategizer's Social Security tab claims from.
     */
    public function applyBenefits(ApplyProjectedBenefitsRequest $request, SocialSecurityProjectorBoard $board): RedirectResponse
    {
        $people = $board->project($request->user(), $request->validated())['people'];

        Profile::saveFor($request->user(), [
            'ss_monthly_benefit' => $people['self']['pia_today'],
            ...(isset($people['spouse']) ? ['spouse_ss_monthly_benefit' => $people['spouse']['pia_today']] : []),
        ]);

        return back(fallback: route('finance.projectors', 'social-security'))->with('success', 'Projected benefits saved to the Retirement Strategizer.');
    }
}
