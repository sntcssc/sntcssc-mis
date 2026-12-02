@php
    $siteName = \App\Models\Setting::siteName();
    $appName = \App\Models\Setting::appName();
    $pageTitleSuffix = \App\Models\Setting::get('general.title', $appName);
    $siteFavicon = \App\Models\Setting::faviconUrl(fallback: false);
    $faviconUrl = \App\Models\Setting::faviconUrl(fallback: true);
    $siteLogo = \App\Models\Setting::logoUrl();

    $metaTitle = \App\Models\Setting::get('seo.meta_title', filled($title ?? null) ? $title.' - '.$pageTitleSuffix : $pageTitleSuffix);
    $metaDescription = \App\Models\Setting::get('seo.meta_description', \App\Models\Setting::get('general.site_description', ''));
    $metaKeywords = \App\Models\Setting::get('seo.meta_keywords', '');
    $canonicalUrl = \App\Models\Setting::get('seo.canonical_url', request()->url());
    $ogImage = \App\Models\Setting::get('seo.og_image');
    $ogImageUrl = $ogImage ? \App\Services\FileUploadService::url((string) $ogImage) : $siteLogo;
    if ($ogImageUrl && ! str_starts_with($ogImageUrl, 'http://') && ! str_starts_with($ogImageUrl, 'https://')) {
        $ogImageUrl = url($ogImageUrl);
    }
    if (! $ogImageUrl) {
        foreach (['images/og-image.jpg', 'logo.jpg', 'images/logo.png', 'apple-touch-icon.png'] as $fallbackAsset) {
            if (file_exists(public_path($fallbackAsset))) {
                $ogImageUrl = url($fallbackAsset);
                break;
            }
        }
    }
    $twitterHandle = \App\Models\Setting::get('seo.twitter_handle', '@sntcssc');
    $gaId = \App\Models\Setting::get('seo.google_analytics_id');
    $developedBy = (string) \App\Models\Setting::get('system.developed_by', 'SNT CSSC IT Team');
    $developerGithub = (string) \App\Models\Setting::get('system.developer_github', '');
    $ogLocale = app()->getLocale() === 'bn' ? 'bn_IN' : 'en_IN';
@endphp

<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta name="csrf-token" content="{{ csrf_token() }}" />
@if ($developedBy !== '')
    <meta name="author" content="{{ $developedBy }}" />
    <meta name="developer" content="{{ $developedBy }}" />
@endif
@if ($developerGithub !== '')
    <meta name="developer:github" content="{{ $developerGithub }}" />
    <link rel="author" href="{{ $developerGithub }}" />
@endif
@php
    $chatTransportDriver = (string) \App\Models\Setting::get('chat.transport_driver', 'hybrid');
    $broadcastDriver = config('broadcasting.default');

    // WebSockets are active only when broadcast driver is configured and chat transport is not pure polling
    $websocketEnabled = ! in_array($broadcastDriver, ['null', 'log', 'none', null], true) && $chatTransportDriver !== 'polling';

    $reverbKey = $websocketEnabled ? config('broadcasting.connections.reverb.key') : null;
    $reverbHost = config('broadcasting.connections.reverb.options.host');
    if (($reverbHost === 'localhost' || $reverbHost === '127.0.0.1') && request()->getHost() && ! in_array(request()->getHost(), ['localhost', '127.0.0.1', '::1'], true)) {
        $reverbHost = request()->getHost();
    }
    $reverbPort = config('broadcasting.connections.reverb.options.port', 8080);
    $reverbScheme = config('broadcasting.connections.reverb.options.scheme', 'http');
    $pusherKey = $websocketEnabled ? config('broadcasting.connections.pusher.key') : null;
    $pusherCluster = config('broadcasting.connections.pusher.options.cluster', 'mt1');
    $pusherScheme = config('broadcasting.connections.pusher.options.scheme', 'https');
@endphp
<meta name="broadcast-driver" content="{{ $websocketEnabled ? $broadcastDriver : 'null' }}" />
<meta name="chat-transport-driver" content="{{ $chatTransportDriver }}" />
<meta name="websocket-enabled" content="{{ $websocketEnabled ? 'true' : 'false' }}" />
@if ($websocketEnabled && $reverbKey)
<meta name="reverb-key" content="{{ $reverbKey }}" />
<meta name="reverb-host" content="{{ $reverbHost }}" />
<meta name="reverb-port" content="{{ $reverbPort }}" />
<meta name="reverb-scheme" content="{{ $reverbScheme }}" />
@endif
@if ($websocketEnabled && $pusherKey)
<meta name="pusher-key" content="{{ $pusherKey }}" />
<meta name="pusher-cluster" content="{{ $pusherCluster }}" />
<meta name="pusher-scheme" content="{{ $pusherScheme }}" />
@endif

<title>
    {{ filled($title ?? null) ? $title.' - '.$pageTitleSuffix : $pageTitleSuffix }}
</title>

@if ($metaDescription)
    <meta name="description" content="{{ $metaDescription }}" />
@endif
@if ($metaKeywords)
    <meta name="keywords" content="{{ $metaKeywords }}" />
@endif
<link rel="canonical" href="{{ $canonicalUrl }}" />

<!-- Open Graph / Social Cards -->
<meta property="og:site_name" content="{{ $siteName }}" />
<meta property="og:locale" content="{{ $ogLocale }}" />
<meta property="og:type" content="website" />
<meta property="og:url" content="{{ $canonicalUrl }}" />
<meta property="og:title" content="{{ filled($title ?? null) ? $title.' - '.$pageTitleSuffix : $metaTitle }}" />
@if ($metaDescription)
    <meta property="og:description" content="{{ $metaDescription }}" />
@endif
@if ($ogImageUrl)
    <meta property="og:image" content="{{ $ogImageUrl }}" />
    @if (str_starts_with($ogImageUrl, 'https://'))
        <meta property="og:image:secure_url" content="{{ $ogImageUrl }}" />
    @endif
    <meta property="og:image:width" content="1200" />
    <meta property="og:image:height" content="630" />
    <meta property="og:image:alt" content="{{ filled($title ?? null) ? $title.' - '.$pageTitleSuffix : $metaTitle }}" />
    <meta itemprop="image" content="{{ $ogImageUrl }}" />
@endif

<!-- Twitter Cards -->
<meta name="twitter:card" content="summary_large_image" />
<meta name="twitter:site" content="{{ $twitterHandle }}" />
<meta name="twitter:title" content="{{ filled($title ?? null) ? $title.' - '.$pageTitleSuffix : $metaTitle }}" />
@if ($metaDescription)
    <meta name="twitter:description" content="{{ $metaDescription }}" />
@endif
@if ($ogImageUrl)
    <meta name="twitter:image" content="{{ $ogImageUrl }}" />
    <meta name="twitter:image:alt" content="{{ filled($title ?? null) ? $title.' - '.$pageTitleSuffix : $metaTitle }}" />
@endif

<link rel="icon" href="{{ $faviconUrl }}" sizes="any">
@if (!$siteFavicon)
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
@endif

@if ($gaId)
    <!-- Google Analytics -->
    <script async src="https://www.googletagmanager.com/gtag/js?id={{ $gaId }}"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag(){dataLayer.push(arguments);}
        gtag('js', new Date());
        gtag('config', '{{ $gaId }}');
    </script>
@endif

@fonts

@vite(['resources/css/app.css', 'resources/js/app.js'])

@include('partials.theme-styles')

@php
    $appDarkMode = (string) \App\Models\Setting::get('appearance.dark_mode', 'system');
@endphp
<script>
    (function () {
        var defaultTheme = @js($appDarkMode ?: 'system');
        window.APP_DEFAULT_THEME = defaultTheme;
        var theme = defaultTheme;
        try {
            var stored = localStorage.getItem('theme');
            if (stored) {
                theme = stored;
            }
        } catch (e) {}

        var dark = theme === 'dark'
            || (theme === 'system' && (defaultTheme === 'dark' || window.matchMedia('(prefers-color-scheme: dark)').matches));

        document.documentElement.classList.toggle('dark', dark);
        document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
    })();
</script>
