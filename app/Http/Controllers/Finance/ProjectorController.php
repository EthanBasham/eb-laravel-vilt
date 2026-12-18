<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as FileResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveProjectorDollarsRequest;
use App\Models\Finance\Profile;
use App\Services\Finance\AccountProjectionCsv;
use App\Services\Finance\AccountProjectorBoard;
use App\Services\Finance\ProjectorBoard;
use App\Services\Finance\RealEstateProjectorBoard;
use App\Services\Finance\SocialSecurityProjectorBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Projectors: one tool to a tab, each projecting a part of the fleet.
 * The Portfolio and Social Security projectors are always there; the account
 * projectors (IRAs, 401(k)s, 457(b)s, HSAs) and the Real Estate one only
 * when the fleet holds what they project.
 *
 * Which dollars they show is one choice for all of them, kept on the profile
 * and set from their tab bar: it is passed in as the `dollars` input, never
 * read from the address, so a tool's own query cannot hold on to an old one.
 */
class ProjectorController extends Controller
{
    public function index(Request $request, ProjectorBoard $portfolio, AccountProjectorBoard $accounts, SocialSecurityProjectorBoard $socialSecurity, RealEstateProjectorBoard $realEstate, string $tool = 'portfolio'): Response|RedirectResponse
    {
        $user = $request->user();
        $dollars = Profile::for($user)->projector_dollars;
        $input = [...$request->query(), 'dollars' => $dollars];
        $tools = [
            ['key' => 'portfolio', 'label' => 'Portfolio'],
            ...$accounts->toolsFor($user),
            ...($realEstate->appliesTo($user) ? [['key' => 'real-estate', 'label' => 'Real Estate']] : []),
            ['key' => 'social-security', 'label' => 'Social Security'],
        ];

        if (! in_array($tool, array_column($tools, 'key'), true)) {
            return redirect()->route('finance.projectors');
        }

        if ($tool === 'portfolio') {
            return Inertia::render('PortfolioProjector', [...$portfolio->for($user, $input), 'tools' => $tools, 'dollars' => $dollars]);
        }

        if ($tool === 'real-estate') {
            return Inertia::render('RealEstateProjector', [...$realEstate->for($user, $input), 'tools' => $tools, 'dollars' => $dollars]);
        }

        if ($tool === 'social-security') {
            return Inertia::render('SocialSecurityProjector', [...$socialSecurity->for($user, $input), 'tools' => $tools, 'dollars' => $dollars]);
        }

        return Inertia::render('AccountProjector', [...$accounts->for($user, $tool, $input), 'tools' => $tools, 'dollars' => $dollars]);
    }

    /** An account projector's year-by-year figures, for the inputs on the page, as a CSV. */
    public function export(Request $request, AccountProjectorBoard $accounts, AccountProjectionCsv $csv, string $tool): FileResponse
    {
        abort_unless($accounts->appliesTo($request->user(), $tool), 404);

        $input = [...$request->query(), 'dollars' => Profile::for($request->user())->projector_dollars];

        return response($csv->for($request->user(), $tool, $input), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$tool.'-projection-'.now()->toDateString().'.csv"',
        ]);
    }

    /** Which dollars every projector shows, kept until changed. */
    public function updateDollars(SaveProjectorDollarsRequest $request): RedirectResponse
    {
        Profile::saveFor($request->user(), ['projector_dollars' => $request->validated('dollars')]);

        return back(fallback: route('finance.projectors'));
    }
}
