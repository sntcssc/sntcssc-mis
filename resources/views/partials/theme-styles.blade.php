@php
    $themeCss = \App\Support\ThemePresets::generateCss();
@endphp
<style id="app-dynamic-theme">
{!! $themeCss !!}
</style>
<script>
    window.addEventListener('theme-css-updated', function (e) {
        const detail = Array.isArray(e.detail) ? e.detail[0] : (e.detail || {});
        if (detail.css) {
            const styleEl = document.getElementById('app-dynamic-theme');
            if (styleEl) {
                styleEl.textContent = detail.css;
            }
        }
        if (detail.defaultMode) {
            window.APP_DEFAULT_THEME = detail.defaultMode;
            if (window.SntcsscTheme && !localStorage.getItem('theme')) {
                window.SntcsscTheme.apply();
            }
        }
    });
</script>
