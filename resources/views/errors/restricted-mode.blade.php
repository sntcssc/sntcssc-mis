@php
    $mode = $context['mode'] ?? \App\Enums\SiteMode::Testing;
    $policy = $context['policy'] ?? null;
    $appEnv = strtoupper((string) ($context['app_env'] ?? app()->environment()));
    $reason = $context['restriction_reason'] ?? __('Access is restricted in the current site mode.');
    $banner = $context['banner'] ?? [];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => request()->cookie('theme') === 'dark'])>
    <head>
        @include('partials.head', ['title' => $mode->label()])
    </head>
    <body class="min-h-screen bg-background text-foreground antialiased">
        <div class="fixed top-4 right-4 z-50">
            <x-ui.theme-toggle/>
        </div>

        <main class="min-h-screen flex items-center justify-center px-4 py-12">
            <div class="w-full max-w-lg rounded-2xl border border-border bg-card p-6 sm:p-8 shadow-lg space-y-6">
                <div class="flex items-start justify-between gap-4">
                    <div class="flex items-center gap-3">
                        <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-amber-500/15 text-amber-600 dark:text-amber-400">
                            <x-icon name="shield-alert" class="h-6 w-6"/>
                        </div>
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="inline-flex items-center rounded-full bg-amber-500/15 px-2.5 py-0.5 text-xs font-bold uppercase tracking-wider text-amber-700 dark:text-amber-300">
                                    {{ $mode->shortLabel() }}
                                </span>
                                <span class="inline-flex items-center rounded-full bg-secondary px-2 py-0.5 text-[11px] font-medium text-muted-foreground">
                                    {{ __('ENV: :env', ['env' => $appEnv]) }}
                                </span>
                            </div>
                            <h1 class="mt-1.5 text-xl font-bold tracking-tight">
                                {{ $banner['title'] ?? $mode->label() }}
                            </h1>
                        </div>
                    </div>
                </div>

                <div class="rounded-xl border border-border bg-secondary/40 p-4 text-sm text-muted-foreground space-y-2">
                    <p class="font-medium text-foreground">{{ $reason }}</p>
                    @if (! empty($banner['message']))
                        <p class="text-xs leading-relaxed">{{ $banner['message'] }}</p>
                    @endif
                    @if ($policy && ($policy->starts_at || $policy->ends_at))
                        <p class="text-xs text-muted-foreground pt-1 border-t border-border/60">
                            {{ __('Window:') }}
                            {{ $policy->starts_at?->format('M d, Y H:i') ?? __('Now') }}
                            &ndash;
                            {{ $policy->ends_at?->format('M d, Y H:i') ?? __('Until further notice') }}
                        </p>
                    @endif
                </div>

                @if (session('status'))
                    <div class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-xs text-emerald-700 dark:text-emerald-300">
                        {{ session('status') }}
                    </div>
                @endif

                <form method="POST" action="{{ route('site-mode.unlock') }}" class="space-y-4">
                    @csrf
                    <div>
                        <label for="access_code" class="block text-xs font-semibold uppercase tracking-wider text-muted-foreground mb-1.5">
                            {{ __('Invite Code or Bypass Token') }}
                        </label>
                        <input
                            id="access_code"
                            name="access_code"
                            type="text"
                            required
                            autocomplete="off"
                            placeholder="{{ __('Enter access code (e.g. SNT-XXXX-XXXX-XXXX)') }}"
                            class="w-full h-11 rounded-lg border border-border bg-background px-3.5 text-sm focus:outline-none focus:ring-2 focus:ring-primary/40"
                        />
                        @error('access_code')
                            <p class="mt-1.5 text-xs font-medium text-rose-500">{{ $message }}</p>
                        @enderror
                    </div>

                    <button
                        type="submit"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground shadow-sm transition-opacity hover:opacity-90 cursor-pointer"
                    >
                        <x-icon name="key-round" class="h-4 w-4"/>
                        {{ __('Unlock Access') }}
                    </button>
                </form>

                <div class="flex flex-wrap items-center justify-between gap-3 pt-4 border-t border-border text-xs text-muted-foreground">
                    <span>{{ $appName ?? \App\Models\Setting::appName() }}</span>
                    @if (Route::has('login'))
                        <a href="{{ route('login') }}" class="inline-flex items-center gap-1.5 font-semibold text-primary hover:underline">
                            <x-icon name="log-in" class="h-3.5 w-3.5"/>
                            {{ __('Authorized Sign In') }}
                        </a>
                    @endif
                </div>
            </div>
        </main>
    </body>
</html>
