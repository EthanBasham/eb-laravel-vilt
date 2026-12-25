{{--
    Root view for the Financial Fleet sub-project — the only page its Inertia
    app renders into. A sibling of wot.blade.php, and separate from it for the
    same reason that one is separate from layouts/app.blade.php: each island
    loads its own Vue bundle and nothing else's.

    Selected by HandleFinanceInertiaRequests::$rootView, which is applied to
    the /finance route group alone — see routes/web.php.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title inertia>Financial Fleet</title>

        {{--
            For /finance only, as wot.blade.php's are for /wot: the base site
            declares none and gets the root /favicon.ico. The ship is
            Components/IconBattleshipBow.vue on the app's green. The Apple icon
            has square corners because iOS rounds them itself.
        --}}
        <link rel="icon" href="/images/finance/favicon/favicon-32.png" sizes="32x32" type="image/png">
        <link rel="icon" href="/images/finance/favicon/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/images/finance/favicon/apple-touch-icon.png">

        @fonts
        @vite(['resources/css/app.css', 'resources/js/finance/app.js'])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
