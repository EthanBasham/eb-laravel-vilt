<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveGlanceSettingsRequest;
use App\Models\Finance\Profile;

/**
 * Month at a Glance's choices, kept on the profile: which accounts the cash
 * chart follows, and which pays the estimated taxes.
 */
class GlanceSettingsController extends Controller
{
    public function update(SaveGlanceSettingsRequest $request): RedirectResponse
    {
        Profile::query()->updateOrCreate(['user_id' => $request->user()->id], [
            'glance_account_ids' => array_map(intval(...), $request->validated('account_ids') ?? []),
            'tax_payment_account_id' => $request->validated('tax_payment_account_id'),
        ]);

        return back(fallback: route('finance.glance'));
    }
}
