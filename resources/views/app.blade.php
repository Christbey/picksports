<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"  @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        @php
            $siteAssetStorage = app(\App\Services\SiteAssetStorage::class);
            $appName = config('app.name', 'PickSports');
            $betaEnabled = (bool) config('app.beta_enabled', true);
            $betaLabel = trim((string) config('app.beta_label', 'BETA'));
            $baseUrl = rtrim(config('app.url', 'https://picksports.app'), '/');
            $canonicalUrl = url()->current();
            $path = trim(request()->path(), '/');
            $sensitiveDocument = \App\Support\Privacy\SensitiveDocument::matches(request());
            $sensitivePaths = \App\Support\Privacy\SensitiveDocument::paths();
            $isPublicPage = ! request()->is([
                'dashboard',
                'my-bets',
                'settings*',
                'admin*',
                'subscription*',
                '*-predictions',
                '*-team-metrics',
                '*-player-stats',
                '*-player-props',
                'nba/*',
                'wnba/*',
                'nfl/*',
                'cfb/*',
                'cbb/*',
                'wcbb/*',
                'mlb/*',
            ]);
            $showAdsense = ! $sensitiveDocument && auth()->guest() && ($isPublicPage || request()->is([
                'nba/*',
                'wnba/*',
                'nfl/*',
                'cfb/*',
                'cbb/*',
                'wcbb/*',
                'mlb/*',
            ]));

            $defaultDescription = 'Sports predictions, analytics, and live game insights.';
            $descriptionMap = [
                '' => 'Beat the books with data-driven sports betting predictions and analytics.',
                'performance' => 'See verified PickSports performance metrics, ROI, and recent results.',
                'terms' => 'Review PickSports terms of service.',
                'privacy' => 'Review the PickSports privacy policy.',
                'responsible-gambling' => 'Learn PickSports responsible gambling principles and resources.',
            ];
            $metaTitle = $appName;
            $metaDescription = $descriptionMap[$path] ?? $defaultDescription;
            $ogImage = $siteAssetStorage->publicUrl('share').'?v=20260316-3';
            $ogImageAlt = 'PickSports PS gradient logo';
            $siteIcon512 = $siteAssetStorage->publicUrl('icon_512');
            $siteIcon192 = $siteAssetStorage->publicUrl('icon_192');
            $siteIcon512Maskable = $siteAssetStorage->publicUrl('icon_512_maskable');
            $siteAppleTouchIcon = $siteAssetStorage->publicUrl('apple_touch_icon');
            $siteFaviconSvg = $siteAssetStorage->publicUrl('favicon_svg');

            if ($path === 'login') {
                $metaTitle = 'Log in to PickSports';
                $metaDescription = 'Sign in to PickSports with passkey, Google, or email to access predictions and your March Madness bracket.';
            }

            if ($path === 'register') {
                $metaTitle = 'Create your PickSports account';
                $metaDescription = 'Create your PickSports account to join bracket groups, save picks, and compete on the leaderboard.';

                $inviteToken = trim((string) request()->query('invite', ''));
                if ($inviteToken !== '') {
                    $invitation = \App\Models\GroupInvitation::query()
                        ->with('group')
                        ->where('token', $inviteToken)
                        ->first();

                    if ($invitation && $invitation->isPending()) {
                        $groupName = $invitation->group?->name ?: 'a PickSports bracket group';
                        $metaTitle = "Join {$groupName} on {$appName}";
                        $metaDescription = "Accept your invitation to join {$groupName}, create your account, and complete your March Madness bracket on {$appName}.";
                    }
                }

                $joinToken = trim((string) request()->query('join', ''));
                if ($joinToken !== '') {
                    $joinLink = \App\Models\GroupJoinLink::query()
                        ->with('group')
                        ->where('token', $joinToken)
                        ->first();

                    if ($joinLink && $joinLink->isActive()) {
                        $groupName = $joinLink->group?->name ?: 'a PickSports bracket group';
                        $metaTitle = "Join {$groupName} on {$appName}";
                        $metaDescription = "Use this shared link to join {$groupName}, create your account, and fill out your March Madness bracket on {$appName}.";
                    }
                }
            }

            $segments = array_values(array_filter(explode('/', $path)));
            $breadcrumbItems = [[
                '@type' => 'ListItem',
                'position' => 1,
                'name' => 'Home',
                'item' => $baseUrl.'/',
            ]];

            $runningPath = '';
            foreach ($segments as $index => $segment) {
                $runningPath .= '/'.$segment;
                $breadcrumbItems[] = [
                    '@type' => 'ListItem',
                    'position' => $index + 2,
                    'name' => ucfirst(str_replace('-', ' ', $segment)),
                    'item' => $baseUrl.$runningPath,
                ];
            }

            $schemas = [
                [
                    '@context' => 'https://schema.org',
                    '@type' => 'Organization',
                    'name' => $appName,
                    'url' => $baseUrl,
                    'logo' => $siteIcon512,
                ],
                [
                    '@context' => 'https://schema.org',
                    '@type' => 'WebSite',
                    'name' => $appName,
                    'url' => $baseUrl,
                ],
                [
                    '@context' => 'https://schema.org',
                    '@type' => 'BreadcrumbList',
                    'itemListElement' => $breadcrumbItems,
                ],
            ];

            if (request()->is(['terms', 'privacy', 'responsible-gambling'])) {
                $schemas[] = [
                    '@context' => 'https://schema.org',
                    '@type' => 'Article',
                    'headline' => ucfirst(str_replace('-', ' ', $path)).' - '.$appName,
                    'mainEntityOfPage' => $canonicalUrl,
                    'publisher' => [
                        '@type' => 'Organization',
                        'name' => $appName,
                    ],
                ];
            }

            if (request()->is(['nba/games/*', 'wnba/games/*', 'nfl/games/*', 'mlb/games/*', 'cbb/games/*', 'wcbb/games/*'])) {
                $schemas[] = [
                    '@context' => 'https://schema.org',
                    '@type' => 'SportsEvent',
                    'name' => $appName.' Game Analysis',
                    'url' => $canonicalUrl,
                ];
            }
        @endphp
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="color-scheme" content="light dark">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script nonce="{{ request()->attributes->get(\App\Http\Middleware\AddSecurityHeaders::NONCE_ATTRIBUTE) }}">
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';
                const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }

                if (isStandalone) {
                    document.documentElement.classList.add('is-standalone');
                }
            })();
        </script>

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: oklch(1 0 0);
            }

            html.dark {
                background-color: oklch(0.145 0 0);
            }
        </style>

        <title inertia>{{ $appName }}</title>

        <meta name="application-name" content="{{ $appName }}">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-title" content="{{ $appName }}">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <meta name="format-detection" content="telephone=no">
        <meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="#0b0f19" media="(prefers-color-scheme: dark)">
        <meta name="description" content="{{ $metaDescription }}">
        @if ($showAdsense)
            <meta name="google-adsense-account" content="ca-pub-2394264248851783">
        @endif
        <meta name="robots" content="{{ ($isPublicPage && ! $sensitiveDocument) ? 'index,follow' : 'noindex,nofollow' }}">
        <link rel="canonical" href="{{ $canonicalUrl }}">
        <link rel="alternate" hreflang="en-US" href="{{ $canonicalUrl }}">
        <link rel="alternate" hreflang="x-default" href="{{ $canonicalUrl }}">
        <meta property="og:type" content="website">
        <meta property="og:site_name" content="{{ $appName }}">
        <meta property="og:title" content="{{ $metaTitle }}">
        <meta property="og:description" content="{{ $metaDescription }}">
        <meta property="og:url" content="{{ $canonicalUrl }}">
        <meta property="og:image" content="{{ $ogImage }}">
        <meta property="og:image:alt" content="{{ $ogImageAlt }}">
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:title" content="{{ $metaTitle }}">
        <meta name="twitter:description" content="{{ $metaDescription }}">
        <meta name="twitter:image" content="{{ $ogImage }}">
        <meta name="twitter:image:alt" content="{{ $ogImageAlt }}">

        <link rel="icon" href="{{ $siteFaviconSvg }}" type="image/svg+xml">
        <link rel="shortcut icon" href="{{ $siteFaviconSvg }}" type="image/svg+xml">
        <link rel="alternate icon" href="/favicon.ico?v=ps-gradient-1" type="image/x-icon" sizes="32x32">
        <link rel="manifest" href="/site.webmanifest">
        <link rel="apple-touch-icon" href="{{ $siteAppleTouchIcon }}">
        <link rel="icon" type="image/png" sizes="192x192" href="{{ $siteIcon192 }}">
        <link rel="icon" type="image/png" sizes="512x512" href="{{ $siteIcon512 }}">

        <link rel="dns-prefetch" href="//fonts.bunny.net">
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600" rel="stylesheet" />
        <style>
            .beta-indicator { top: 5rem; }
            @media (min-width: 640px) { .beta-indicator { top: 0.75rem; } }
        </style>
        @if ($showAdsense)
            <script nonce="{{ request()->attributes->get(\App\Http\Middleware\AddSecurityHeaders::NONCE_ATTRIBUTE) }}" async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-2394264248851783" crossorigin="anonymous"></script>
        @endif

        @if (! $sensitiveDocument)
        <!-- Google Tag Manager -->
        <script nonce="{{ request()->attributes->get(\App\Http\Middleware\AddSecurityHeaders::NONCE_ATTRIBUTE) }}" id="picksports-tag-manager" data-wait-for-board="{{ auth()->check() && request()->routeIs('cfb-predictions') ? 'true' : 'false' }}">
            (() => {
                window.dataLayer = window.dataLayer || [];
                let waitForBoard = document.currentScript.dataset.waitForBoard === 'true';
                let pageLoaded = document.readyState === 'complete';
                let scheduled = false;
                let deadline;
                const releaseEvents = ['pointerdown', 'keydown', 'wheel', 'click', 'inertia:before', 'popstate'];

                function load() {
                    if (window.__psGtmLoaded) return;
                    window.__psGtmLoaded = true;
                    window.clearTimeout(deadline);
                    window.removeEventListener('picksports:board-settled', onBoardSettled);
                    releaseEvents.forEach((event) => window.removeEventListener(event, onInteraction, true));

                    window.dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' });
                    const script = document.createElement('script');
                    script.async = true;
                    script.src = 'https://www.googletagmanager.com/gtm.js?id=GTM-P5NFGS3P';
                    document.head.appendChild(script);
                }

                function schedule() {
                    if (scheduled || window.__psGtmLoaded) return;
                    scheduled = true;
                    if ('requestIdleCallback' in window) {
                        window.requestIdleCallback(load, { timeout: 3000 });
                    } else {
                        window.setTimeout(load, 1500);
                    }
                }

                function onBoardSettled() {
                    waitForBoard = false;
                    if (pageLoaded) schedule();
                }

                function onInteraction() {
                    waitForBoard = false;
                    if (pageLoaded) load();
                }

                function onPageLoad() {
                    pageLoaded = true;
                    if (waitForBoard) {
                        // A slow board must not hold the container indefinitely.
                        deadline = window.setTimeout(load, 1500);
                    } else {
                        schedule();
                    }
                }

                if (waitForBoard) {
                    window.addEventListener('picksports:board-settled', onBoardSettled, { once: true });
                    releaseEvents.forEach((event) => window.addEventListener(event, onInteraction, { capture: true, passive: true }));
                }
                if (pageLoaded) onPageLoad();
                else window.addEventListener('load', onPageLoad, { once: true });
            })();
        </script>
        <!-- End Google Tag Manager -->
        @endif

        @foreach ($schemas as $schema)
            <script nonce="{{ request()->attributes->get(\App\Http\Middleware\AddSecurityHeaders::NONCE_ATTRIBUTE) }}" type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
        @endforeach

        <meta name="ps-sensitive-paths" content="{{ json_encode($sensitivePaths) }}">
        <meta name="ps-sensitive-document" content="{{ $sensitiveDocument ? 'true' : 'false' }}">
        @if ($sensitiveDocument)
            <meta name="referrer" content="no-referrer">
        @endif
        @vite(['resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @if (! $sensitiveDocument)
        <!-- Google Tag Manager (noscript) -->
        <noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-P5NFGS3P"
        height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
        <!-- End Google Tag Manager (noscript) -->
        @endif
        @if ($betaEnabled && $betaLabel !== '')
            <div
                class="beta-indicator pointer-events-none fixed right-3 z-[100] rounded-full border border-amber-300 bg-amber-100/95 px-2.5 py-1 text-[10px] font-bold tracking-[0.2em] text-amber-900 shadow-sm dark:border-amber-700 dark:bg-amber-900/90 dark:text-amber-100"
                aria-label="Beta indicator"
            >
                {{ $betaLabel }}
            </div>
        @endif
        {{-- Keep this exclusion inside the document body and outside the Vue mount.
             Safari Reader penalizes ancestor IDs/classes containing "comment";
             both tokens prevent expanded app panels being mistaken for articles.
             Render it before app content so automatic Reader cannot cache a candidate. --}}
        <div id="app-reader-comment" class="reader-comment contents">
            @inertia
        </div>
    </body>
</html>
