<?php

use App\Models\Finance\Actual;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\IncomeShift;
use App\Models\Finance\Profile;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\TaxCalculator;

beforeEach(fn () => test()->travelTo('2026-10-15 09:00:00'));

/** @return array{user: User, bucket: Flow} */
function preachingBucket(): array
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 0]);
    $bucket = Flow::factory()->income('bucket')->create(['user_id' => $user->id, 'name' => 'Preaching', 'amount' => 0]);

    return compact('user', 'bucket');
}

/** A one-time contract income of the user's. */
function gig(User $user, string $on, float $amount, array $more = []): Flow
{
    return Flow::factory()->income('contract')->create(['user_id' => $user->id, 'name' => 'Preaching', 'amount' => $amount, 'frequency' => 'once', 'starts_on' => $on, ...$more]);
}

/** @return array<string, mixed> */
function bucketPayload(array $overrides = []): array
{
    return ['direction' => 'income', 'category' => 'bucket', 'name' => 'Preaching', 'amount' => 500, 'frequency' => 'once', 'annual_growth_rate' => 0, 'taxation' => 'w2', 'taxed_portion' => 100, 'is_essential' => false, 'starts_on' => '2026-11-01', ...$overrides];
}

it('creates a bucket with no amount, timing or tax of its own, whatever is sent', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), bucketPayload())->assertSessionHasNoErrors();

    expect(Flow::query()->sole())
        ->is_bucket->toBeTrue()->amount->toBe(0.0)->frequency->toBe('monthly')->taxation->toBeNull()->starts_on->toBeNull();
});

it('adds a one-time income to a bucket, and refuses a recurring one', function () {
    ['user' => $user, 'bucket' => $bucket] = preachingBucket();
    $payload = ['direction' => 'income', 'category' => 'contract', 'name' => 'Preaching at Smartt', 'amount' => 450, 'frequency' => 'once', 'starts_on' => '2026-11-08', 'annual_growth_rate' => 0, 'taxation' => 'self_employed', 'taxed_portion' => 100, 'is_essential' => false, 'parent_id' => $bucket->id];

    $this->actingAs($user)->post(route('finance.flows.store'), [...$payload, 'frequency' => 'monthly'])
        ->assertSessionHasErrors(['frequency' => 'Preaching holds one-time incomes only.']);
    $this->actingAs($user)->post(route('finance.flows.store'), $payload)->assertSessionHasNoErrors();

    expect($bucket->children()->sole())->name->toBe('Preaching at Smartt')->taxation->toBe('self_employed');
});

it('moves one-time incomes in, keeping their account and tax but not their armada, and leaves anything else out', function () {
    ['user' => $user, 'bucket' => $bucket] = preachingBucket();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id]);
    $first = gig($user, '2026-06-07', 125, ['account_id' => $checking->id, 'armada_id' => null]);
    $second = gig($user, '2026-12-13', 600);
    $salary = Flow::factory()->income()->create(['user_id' => $user->id]);

    $this->actingAs($user)->post(route('finance.buckets.gather', $bucket), ['flow_ids' => [$first->id, $second->id, $salary->id]])
        ->assertSessionHasErrors('flow_ids.2');
    $this->actingAs($user)->post(route('finance.buckets.gather', $bucket), ['flow_ids' => [$first->id, $second->id]])->assertSessionHasNoErrors();

    expect($first->fresh())->parent_id->toBe($bucket->id)->account_id->toBe($checking->id)->taxation->toBe('self_employed')
        ->and($second->fresh()->parent_id)->toBe($bucket->id)
        ->and($salary->fresh()->parent_id)->toBeNull();
});

it('will not move another user\'s income in', function () {
    ['user' => $user, 'bucket' => $bucket] = preachingBucket();
    $theirs = gig(User::factory()->create(), '2026-06-07', 125);

    $this->actingAs($user)->post(route('finance.buckets.gather', $bucket), ['flow_ids' => [$theirs->id]])->assertSessionHasErrors('flow_ids.0');

    expect($theirs->fresh()->parent_id)->toBeNull();
});

it('comes to its items in every year and month, and is taxed by each item\'s own treatment', function () {
    ['user' => $user, 'bucket' => $bucket] = preachingBucket();
    $bucket->gather(collect([gig($user, '2026-06-07', 125), gig($user, '2026-11-08', 600), gig($user, '2027-02-01', 300)]));

    $bucket = app(Fleet::class)->flows($user)->firstWhere('id', $bucket->id);
    $leaves = app(Fleet::class)->flowLeaves(collect([$bucket]));

    expect($bucket->amountInYear(2026))->toBe(725.0)
        ->and($bucket->amountInYear(2027))->toBe(300.0)
        ->and($bucket->landedIn(now()->setDate(2026, 11, 1)))->toBe(600.0)
        ->and($leaves->pluck('taxation')->unique()->all())->toBe(['self_employed']);
});

it('lists the bucket as one line on Income & expenses, and shows its items by year on its page', function () {
    ['user' => $user, 'bucket' => $bucket] = preachingBucket();
    $june = gig($user, '2026-06-07', 125);
    $bucket->gather(collect([$june, gig($user, '2026-11-08', 600), gig($user, '2025-12-01', 200)]));
    Actual::query()->create(['user_id' => $user->id, 'flow_id' => $june->id, 'month' => '2026-06-01', 'amount' => 150]);
    $loose = gig($user, '2026-12-20', 400, ['name' => 'Wedding']);

    $this->actingAs($user)->get(route('finance.cashflow'))->assertOk()
        ->assertInertia(fn ($page) => $page->has('income', 2)->where('income.0.is_bucket', true)->where('income.1.name', 'Wedding')->where('income.0.items_count', 3)
            ->where('income.0.bucket_year_amount', 725)->where('income.0.bucket_next_on', '2026-11-08'));

    $this->actingAs($user)->get(route('finance.buckets.show', $bucket))->assertOk()
        ->assertInertia(fn ($page) => $page->component('IncomeBucket')
            ->where('years.0.year', 2026)->where('years.0.total', 750)->where('years.1.year', 2025)
            ->where('summary.received', 150)->where('summary.to_come', 600)
            ->where('last_item.category', 'contract')
            ->where('candidates.0.id', $loose->id));
});

it('keeps a bucket\'s incomes when the bucket is removed', function () {
    ['user' => $user, 'bucket' => $bucket] = preachingBucket();
    $bucket->update(['armada_id' => null]);
    $item = gig($user, '2026-11-08', 600);
    $bucket->gather(collect([$item]));

    $this->actingAs($user)->delete(route('finance.flows.destroy', $bucket))->assertRedirect();

    expect(Flow::query()->find($bucket->id))->toBeNull()
        ->and($item->fresh()->parent_id)->toBeNull();
});

it('is no household expense, and shows no page for a flow that is not a bucket', function () {
    ['user' => $user] = preachingBucket();
    $salary = Flow::factory()->income()->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('finance.household'))->assertOk()->assertInertia(fn ($page) => $page->has('households', 0));
    $this->actingAs($user)->get(route('finance.buckets.show', $salary))->assertNotFound();
});

it('lands a bucket item in its bucket\'s account on Month at a Glance when it names none of its own', function () {
    ['user' => $user, 'bucket' => $bucket] = preachingBucket();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'balance' => 1000, 'annual_rate' => 0]);
    $bucket->update(['account_id' => $checking->id]);
    $bucket->gather(collect([gig($user, '2026-11-08', 600)]));

    $cash = $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 11]))->assertOk()->inertiaProps()['month_glance']['cash']['accounts'][0];
    $balances = collect($cash['series'])->pluck('balance', 'date');

    expect($balances['2026-11-07'])->toEqual(1000)->and($balances['2026-11-08'])->toEqual(1600);
});

it('moves the tax on an item\'s pay when the item is shifted', function () {
    ['user' => $user, 'bucket' => $bucket] = preachingBucket();
    $item = gig($user, '2026-11-08', 5000, ['parent_id' => $bucket->id, 'taxation' => 'self_employed']);
    IncomeShift::factory()->of($item)->create(['from_year' => 2026, 'to_year' => 2027, 'amount' => 5000]);

    $fleet = app(Fleet::class);

    expect(TaxCalculator::yearAmounts($fleet->flowLeaves($fleet->flows($user)), 2026)['amounts']['self_employed'])->toEqual(0.0)
        ->and(TaxCalculator::yearAmounts($fleet->flowLeaves($fleet->flows($user)), 2027)['amounts']['self_employed'])->toEqualWithDelta(5000, 0.01);
});

it('sets every income\'s category and tax from the bucket, and leaves them be once it stops', function () {
    ['user' => $user, 'bucket' => $bucket] = preachingBucket();
    $first = gig($user, '2026-06-07', 125, ['parent_id' => $bucket->id, 'taxation' => 'self_employed', 'earner' => 'spouse']);
    $second = gig($user, '2026-11-08', 600, ['parent_id' => $bucket->id, 'category' => 'business', 'taxation' => 'income_only', 'taxed_portion' => 50]);
    $settings = ['item_category' => 'other_income', 'item_taxation' => 'capital_gains', 'item_taxed_portion' => 80];

    $this->actingAs($user)->patch(route('finance.flows.update', $bucket), bucketPayload($settings))->assertSessionHasNoErrors();

    expect($bucket->fresh())->taxation->toBeNull()->item_category->toBe('other_income')->item_taxation->toBe('capital_gains')->item_taxed_portion->toBe(80.0);

    foreach ([$first, $second] as $item) {
        expect($item->fresh())->category->toBe('other_income')->taxation->toBe('capital_gains')->taxed_portion->toBe(80.0)->earner->toBe('self');
    }

    $this->actingAs($user)->patch(route('finance.flows.update', $bucket), bucketPayload(['item_category' => null, 'item_taxation' => 'w2']))->assertSessionHasNoErrors();

    expect($bucket->fresh())->item_category->toBeNull()->item_taxation->toBeNull()->item_taxed_portion->toBeNull()
        ->and($first->fresh())->category->toBe('other_income')->taxation->toBe('capital_gains');
});

it('gives an income added or moved into such a bucket its category and tax, whatever is sent', function () {
    ['user' => $user, 'bucket' => $bucket] = preachingBucket();
    $bucket->update(['item_category' => 'other_income', 'item_taxation' => null, 'item_taxed_portion' => null]);
    $loose = gig($user, '2026-06-07', 125, ['taxation' => 'self_employed']);
    $payload = ['direction' => 'income', 'category' => 'contract', 'name' => 'Preaching at Smartt', 'amount' => 450, 'frequency' => 'once', 'starts_on' => '2026-11-08', 'annual_growth_rate' => 0, 'taxation' => 'self_employed', 'taxed_portion' => 60, 'is_essential' => false, 'parent_id' => $bucket->id];

    $this->actingAs($user)->post(route('finance.flows.store'), $payload)->assertSessionHasNoErrors();
    $this->actingAs($user)->post(route('finance.buckets.gather', $bucket), ['flow_ids' => [$loose->id]])->assertSessionHasNoErrors();

    expect($bucket->children()->get())->toHaveCount(2)
        ->each(fn ($item) => $item->category->toBe('other_income')->taxation->toBeNull()->taxed_portion->toBe(100.0));
});

it('refuses a category that holds items as what a bucket sets', function () {
    ['user' => $user, 'bucket' => $bucket] = preachingBucket();

    $this->actingAs($user)->patch(route('finance.flows.update', $bucket), bucketPayload(['item_category' => 'bucket']))->assertSessionHasErrors('item_category');
});
