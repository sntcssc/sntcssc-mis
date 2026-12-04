@php
    $context = $siteModeContext ?? app(\App\Services\SiteModeService::class)->evaluate(request());
    $showBanner = (bool) ($context['show_banner'] ?? false);
@endphp

@if ($showBanner)
    @php
        $mode = $context['mode'] ?? \App\Enums\SiteMode::Production;
        $banner = $context['banner'] ?? [];
        $severity = $banner['severity'] ?? 'warning';
        $isDismissible = (bool) ($banner['is_dismissible'] ?? false);
        $showEnvBadge = (bool) ($banner['show_environment_badge'] ?? true);
        $blockWrites = (bool) ($banner['block_writes_in_demo'] ?? false);
        $shortLabel = $banner['short_label'] ?? $mode->shortLabel();
        $appEnv = strtoupper((string) ($context['app_env'] ?? app()->environment()));
        $hasBypass = app(\App\Services\SiteModeService::class)->hasValidBypassSession($mode);

        $palette = match ($severity) {
            'danger' => 'bg-rose-600 text-white border-rose-700 dark:bg-rose-900/95 dark:border-rose-700',
            'info' => 'bg-primary text-primary-foreground border-primary/80 dark:bg-primary/90 dark:border-primary',
            'amber', 'warning' => 'bg-amber-500 text-amber-950 border-amber-600 dark:bg-amber-600 dark:text-white dark:border-amber-700',
            default => 'bg-slate-800 text-white border-slate-700',
        };

        $badgePalette = match ($severity) {
            'danger', 'info' => 'bg-white/20 text-white border-white/25',
            'amber', 'warning' => 'bg-amber-950/15 text-amber-950 border-amber-950/20 dark:bg-white/20 dark:text-white dark:border-white/25',
            default => 'bg-white/15 text-white border-white/20',
        };
    @endphp

    <div
        x-data="{
            dismissed: false,
            init() {
                @if ($isDismissible)
                    this.dismissed = sessionStorage.getItem('site_mode_banner_dismissed_{{ $mode->value }}') === '1';
                @endif
            },
            dismiss() {
                this.dismissed = true;
                sessionStorage.setItem('site_mode_banner_dismissed_{{ $mode->value }}', '1');
            }
        }"
        x-show="!dismissed"
        x-cloak
        role="region"
        aria-label="{{ __('Environment Notice') }}"
        class="relative z-20 border-b px-3 sm:px-4 lg:px-6 py-2 text-xs shadow-sm {{ $palette }}"
    >
        <div class="max-w-[1440px] mx-auto flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-start sm:items-center gap-2 min-w-0 flex-1">
                <span class="inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider shrink-0 {{ $badgePalette }}">
                    <x-icon name="alert-triangle" class="h-3 w-3"/>
                    {{ $shortLabel }}
                </span>

                @if ($showEnvBadge && ! $mode->isLive())
                    <span class="hidden sm:inline-flex items-center rounded border px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide shrink-0 {{ $badgePalette }}">
                        {{ __('ENV: :env', ['env' => $appEnv]) }}
                    </span>
                @endif

                @if ($blockWrites)
                    <span class="hidden md:inline-flex items-center rounded border px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide shrink-0 {{ $badgePalette }}">
                        {{ __('Read-Only') }}
                    </span>
                @endif

                <p class="line-clamp-2 sm:truncate font-medium leading-snug">
                    @if (! empty($banner['title']))
                        <strong class="font-semibold">{{ $banner['title'] }}:</strong>
                    @endif
                    <span>{{ $banner['message'] ?? '' }}</span>
                </p>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                @if ($hasBypass)
                    <form method="POST" action="{{ route('site-mode.lock') }}">
                        @csrf
                        <button
                            type="submit"
                            class="inline-flex items-center gap-1 rounded-md border px-2.5 py-1 text-[11px] font-semibold transition-opacity hover:opacity-85 cursor-pointer {{ $badgePalette }}"
                        >
                            <x-icon name="lock" class="h-3 w-3"/>
                            {{ __('Lock Preview') }}
                        </button>
                    </form>
                @endif

                @if ((auth()->user()?->can('site-modes.view') || auth()->user()?->isAdmin()) && Route::has('admin.settings.site-modes') && ! request()->routeIs('admin.settings.site-modes'))
                    <a
                        href="{{ route('admin.settings.site-modes') }}"
                        wire:navigate
                        class="inline-flex items-center gap-1 rounded-md border px-2.5 py-1 text-[11px] font-semibold transition-opacity hover:opacity-85 {{ $badgePalette }}"
                    >
                        <x-icon name="sliders-horizontal" class="h-3 w-3"/>
                        {{ __('Manage Mode') }}
                    </a>
                @endif

                @if ($isDismissible)
                    <button
                        type="button"
                        x-on:click="dismiss()"
                        class="inline-flex h-6 w-6 items-center justify-center rounded-md transition-opacity hover:opacity-80 cursor-pointer {{ $badgePalette }}"
                        aria-label="{{ __('Dismiss notice') }}"
                    >
                        <x-icon name="x" class="h-3.5 w-3.5"/>
                    </button>
                @endif
            </div>
        </div>
    </div>
@endif
