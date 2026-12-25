<?php

use App\Models\User;

/**
 * The ship icon belongs to the sub-project, not the site: see Wot/FaviconTest.
 */
it('serves the ship icons on finance pages', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('finance.fleet'))
        ->assertOk()
        ->assertSee('/images/finance/favicon/favicon.svg', escape: false)
        ->assertSee('/images/finance/favicon/favicon-32.png', escape: false)
        ->assertSee('/images/finance/favicon/apple-touch-icon.png', escape: false);
});

it('keeps the ship icons off the base site', function () {
    $this->get('/')
        ->assertOk()
        ->assertDontSee('/images/finance/favicon/', escape: false);
});

it('has the ship icon files the markup points at', function (string $path) {
    expect(public_path($path))->toBeFile();
})->with([
    'images/finance/favicon/favicon.svg',
    'images/finance/favicon/favicon-32.png',
    'images/finance/favicon/apple-touch-icon.png',
]);
